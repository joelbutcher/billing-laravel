<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Ports;

use Brick\DateTime\Instant;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use JoelButcher\Billing\Contracts\Ports\DeadlineScheduler;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use JoelButcher\Billing\Laravel\Exceptions\UndeliverableDeadline;
use Psl\Json;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Keeps the sagas' deadlines in `billing_deadlines`, for `billing:fire-deadlines` to fire.
 *
 * A deadline is stored with the process that asked for it, so its firing goes back to that saga,
 * which checks the deadline id against the one it holds before acting. The effect drain schedules
 * each deadline inside forProcess(), naming the process from the saga's ScheduleDeadline.
 *
 * - Scheduling an id that exists replaces it, firing time and all, and arms it again.
 * - Cancelling marks an unfired deadline cancelled. An unknown or already-fired id is left alone.
 * - claimDue() claims each due row by setting `fired_at` only where it is still null, so when
 *   several workers fire deadlines at once, each deadline is claimed by exactly one of them.
 */
final class DatabaseDeadlineScheduler implements DeadlineScheduler
{
    public const string TABLE = 'billing_deadlines';

    private ?ProcessStateKey $process = null;

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * Runs the work with every deadline it schedules addressed to the given process.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function forProcess(ProcessStateKey $process, Closure $work): mixed
    {
        $previous = $this->process;
        $this->process = $process;

        try {
            return $work();
        } finally {
            $this->process = $previous;
        }
    }

    /**
     * @throws UndeliverableDeadline when the command is not a DeadlineFired, or no process is set
     */
    public function schedule(DeadlineId $id, Instant $at, object $command): void
    {
        if (! $command instanceof DeadlineFired) {
            throw UndeliverableDeadline::notAFiring($id->value, $command::class);
        }

        $process = $this->process ?? throw UndeliverableDeadline::outsideAnyProcess($id->value);

        $row = [
            'deadline_id' => $id->value,
            'process_type' => $process->type->toString(),
            'tenant_id' => $process->tenant->toString(),
            'correlation_id' => $process->correlation->toString(),
            'process_scope' => $process->scope->unwrapOr(null),
            'fires_at' => self::timestamp($at, roundUp: true),
            'firing' => Json\encode(PayloadValues::instant($command->firedAt)),
            'fired_at' => null,
            'cancelled_at' => null,
        ];

        $this->connection->table(self::TABLE)->upsert(
            [$row],
            ['deadline_id'],
            ['process_type', 'tenant_id', 'correlation_id', 'process_scope', 'fires_at', 'firing', 'fired_at', 'cancelled_at'],
        );
    }

    public function cancel(DeadlineId $id): void
    {
        $this->connection->table(self::TABLE)
            ->where('deadline_id', $id->value)
            ->whereNull('fired_at')
            ->whereNull('cancelled_at')
            ->update(['cancelled_at' => self::timestamp(Instants::now($this->clock))]);
    }

    /**
     * Claims up to $limit deadlines due at $now, earliest first. A deadline another caller has
     * already claimed is skipped, so each one is returned to exactly one caller.
     *
     * @param  positive-int  $limit
     * @param  list<string>  $except  deadline ids to leave unclaimed
     * @return list<ClaimedDeadline>
     */
    public function claimDue(Instant $now, int $limit, array $except = []): array
    {
        return $this->claim($now, $limit, $except, null);
    }

    /**
     * Claims and delivers due deadlines one at a time, each claim in the same transaction as its
     * delivery, so a delivery that throws releases its claim for the next run instead of losing
     * the deadline.
     *
     * A deadline whose delivery throws is passed over for the rest of the run, so it does not hold
     * back the deadlines due after it. Once every other due deadline has been tried, the first
     * delivery failure is thrown.
     *
     * @param  positive-int  $limit
     * @param  Closure(ClaimedDeadline): void  $deliver
     * @return int how many were delivered
     */
    public function fireDue(Instant $now, int $limit, Closure $deliver): int
    {
        return $this->fire($now, $limit, $deliver, null);
    }

    /**
     * Fires one tenant's due deadlines as fireDue() does, leaving every other tenant's untouched.
     *
     * Use it when tenants keep their own time, such as a demo or test run that moves one tenant's
     * clock forward: pass that tenant's instant as $now, and only its deadlines due by then fire.
     *
     * @param  positive-int  $limit
     * @param  Closure(ClaimedDeadline): void  $fire
     * @return int how many were delivered
     */
    public function fireDueFor(TenantId $tenant, Instant $now, int $limit, Closure $fire): int
    {
        return $this->fire($now, $limit, $fire, $tenant);
    }

    /**
     * @param  positive-int  $limit
     * @param  list<string>  $except
     * @return list<ClaimedDeadline>
     */
    private function claim(Instant $now, int $limit, array $except, ?TenantId $tenant): array
    {
        $firedAt = self::timestamp($now);
        $query = $this->connection->table(self::TABLE)
            ->whereNull('fired_at')
            ->whereNull('cancelled_at')
            ->where('fires_at', '<=', $firedAt)
            ->orderBy('fires_at')
            ->orderBy('deadline_id')
            ->limit($limit);

        if ($tenant !== null) {
            $query->where('tenant_id', $tenant->toString());
        }

        if ($except !== []) {
            $query->whereNotIn('deadline_id', $except);
        }

        $claims = [];

        foreach ($query->get() as $row) {
            /** @var object{deadline_id: non-empty-string, process_type: non-empty-string, tenant_id: non-empty-string, correlation_id: non-empty-string, process_scope: ?string, fires_at: string, firing: ?string} $row */
            $claimed = $this->connection->table(self::TABLE)
                ->where('deadline_id', $row->deadline_id)
                ->whereNull('fired_at')
                ->whereNull('cancelled_at')
                ->update(['fired_at' => $firedAt]);

            if ($claimed !== 1) {
                continue;
            }

            $deadline = DeadlineId::fromString($row->deadline_id);
            $claims[] = new ClaimedDeadline(
                new ProcessStateKey(
                    ProcessType::fromString($row->process_type),
                    TenantId::fromString($row->tenant_id),
                    CorrelationId::fromString($row->correlation_id),
                    $row->process_scope === '' ? null : $row->process_scope,
                ),
                new DeadlineFired($deadline, self::firingInstant($row->firing, $row->fires_at)),
            );
        }

        return $claims;
    }

    /**
     * @param  positive-int  $limit
     * @param  Closure(ClaimedDeadline): void  $deliver
     */
    private function fire(Instant $now, int $limit, Closure $deliver, ?TenantId $tenant): int
    {
        $fired = 0;
        $failed = [];
        $failure = null;

        while ($fired < $limit) {
            $attempted = null;

            try {
                $delivered = $this->connection->transaction(function () use ($now, $deliver, $failed, $tenant, &$attempted): bool {
                    $claims = $this->claim($now, 1, $failed, $tenant);

                    foreach ($claims as $claim) {
                        $attempted = $claim->firing->deadline->value;
                        $deliver($claim);
                    }

                    return $claims !== [];
                });
            } catch (Throwable $e) {
                if ($attempted === null) {
                    throw $e;
                }

                $failure ??= $e;
                $failed[] = $attempted;

                continue;
            }

            if (! $delivered) {
                break;
            }

            $fired++;
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $fired;
    }

    private static function firingInstant(?string $firing, string $firesAt): Instant
    {
        if ($firing !== null) {
            return PayloadValues::instantFrom(Json\decode($firing));
        }

        return Instants::fromNative(new DateTimeImmutable($firesAt, new DateTimeZone('UTC')));
    }

    /**
     * The instant to the second, as the timestamp columns store it. A firing time is rounded up,
     * so a deadline is never found due before the instant the saga asked for.
     */
    private static function timestamp(Instant $instant, bool $roundUp = false): string
    {
        if ($roundUp && $instant->getNano() > 0) {
            $instant = Instant::of($instant->getEpochSecond() + 1);
        }

        return Instants::toNative($instant)->format('Y-m-d H:i:s');
    }
}
