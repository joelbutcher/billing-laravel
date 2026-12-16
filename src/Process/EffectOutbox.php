<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process;

use DomainException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Delivery\Events\EffectParked;
use JoelButcher\Billing\Laravel\Delivery\FailurePolicy;
use JoelButcher\Billing\Laravel\EventSourcing\TenantStampedOutboxRepository;
use Psr\Log\LoggerInterface;
use Superscript\Monads\Option\Option;
use Throwable;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Applies the effects waiting in `billing_process_effects`, oldest first within each process, which
 * is the order its saga decided them in.
 *
 * Each effect is applied inside the tenant and correlation of the process that decided it, and is
 * marked applied in the same transaction, so a crash leaves it either applied and marked or neither.
 * The rows of one tenant can be stepped through one at a time with applyNext(), which is how a test
 * or a walkthrough follows a flow. drain() applies everything pending.
 *
 * A command its aggregate refuses is set aside rather than retried: a saga can decide a command
 * the aggregate has since moved past, such as expiring an order that was paid or cancelled while
 * its deadline fired. The refusal recorded nothing, so the row is marked done with the refusal's
 * message in `refusal`, a warning is logged, and the drain carries on as if the command had been a
 * no-op.
 *
 * **Any other failure holds back only that effect's process**, such as a database error, a
 * listener that throws, or a row that no longer decodes (UndecodableEffect, naming the row). What
 * the attempt wrote is rolled back, the failure is recorded on the row and logged, and every other
 * process, in this tenant and others, keeps applying. The effect is tried again after the
 * FailurePolicy's back-off. After its last allowed attempt it is parked: EffectParked is dispatched
 * once the drain's transaction commits, an error is logged, and it waits for `billing:retry`.
 *
 * Notifications are dispatched inside the drain's transaction, so a listener that throws is retried
 * with the effect. Keep synchronous listeners idempotent and inside the database; give a listener
 * that calls anything outside it, such as one sending email, `ShouldQueueAfterCommit`.
 */
final class EffectOutbox
{
    /** @var list<Throwable> every failure this drain has recorded, oldest first */
    private array $failures = [];

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly EffectCodec $codec,
        private readonly EffectApplier $applier,
        private readonly TenantContext $tenants,
        private readonly CorrelationContext $correlations,
        private readonly LoggerInterface $logger,
        private readonly FailurePolicy $policy,
        private readonly Dispatcher $events,
    ) {}

    /**
     * Applies the oldest pending effect of one tenant that may be applied now.
     *
     * @return Option<int> the handled row's id (applied, refused or failed), or None when nothing
     *                     of the tenant's may be applied now
     */
    public function applyNext(TenantId $tenant): Option
    {
        return $this->applyOldest($tenant);
    }

    /**
     * Applies pending effects, oldest first, for one tenant or for every tenant, until none may be
     * applied now or $limit have been handled.
     *
     * @return int how many were handled: applied, refused or failed
     */
    public function drain(?TenantId $tenant = null, int $limit = 200): int
    {
        $handled = 0;

        while ($handled < $limit && $this->applyOldest($tenant)->isSome()) {
            $handled++;
        }

        return $handled;
    }

    /**
     * Whether any effect may be applied now, such as one whose back-off has run out. The relay sweep
     * asks this, so a failed effect is tried again even when nothing new is relayed.
     */
    public function hasEffectsDue(): bool
    {
        return $this->next(null)->exists();
    }

    /**
     * The tenant of the oldest effect that may be applied now, or null when none may. Parked effects,
     * effects backing off and effects waiting behind either are passed over.
     */
    public function nextDueTenant(): ?TenantId
    {
        $tenant = $this->next(null)->value('tenant_id');

        return is_string($tenant) && $tenant !== '' ? TenantId::fromString($tenant) : null;
    }

    /**
     * The failures this drain has recorded, oldest first. The testing helpers rethrow the first, so
     * a test sees the exception rather than an effect quietly backing off.
     *
     * @return list<Throwable>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    /**
     * @return Option<int>
     */
    private function applyOldest(?TenantId $tenant): Option
    {
        $parked = null;

        $handled = $this->connection->transaction(function () use ($tenant, &$parked): ?int {
            $row = $this->next($tenant)
                ->lockForUpdate()
                ->first(['id', 'effect_key', 'process_key', 'tenant_id', 'correlation_id', 'effect_class', 'effect', 'attempts']);

            if ($row === null) {
                return null;
            }

            /** @var object{id: int|string, effect_key: non-empty-string, process_key: string, tenant_id: non-empty-string, correlation_id: non-empty-string, effect_class: string, effect: string, attempts: int|string} $row */
            $id = (int) $row->id;

            try {
                // A savepoint: a failed attempt rolls back whatever it wrote, and only that.
                $refusal = $this->connection->transaction(fn (): ?string => $this->apply(
                    $id,
                    $row->effect_key,
                    $row->tenant_id,
                    $row->correlation_id,
                    $this->codec->decode($id, $row->effect_class, $row->effect),
                ));
            } catch (Throwable $failure) {
                $parked = $this->recordFailure($row, $failure);

                return $id;
            }

            $this->connection->table(DatabaseProcessStateStore::EFFECTS_TABLE)
                ->where('id', $id)
                ->update(['applied_at' => Date::now(), 'refusal' => $refusal]);

            return $id;
        });

        if ($parked !== null) {
            $this->events->dispatch($parked);
        }

        return $handled === null ? None() : Some($handled);
    }

    /**
     * The oldest effect that may be applied now: pending, not parked, not backing off, and the
     * oldest pending effect of its process, so nothing runs ahead of an earlier one that failed.
     */
    private function next(?TenantId $tenant): Builder
    {
        $table = DatabaseProcessStateStore::EFFECTS_TABLE;
        $now = Date::now();

        return $this->connection->table($table)
            ->whereNull('applied_at')
            ->whereNull('parked_at')
            ->where(static fn (Builder $query) => $query->whereNull('available_at')->orWhere('available_at', '<=', $now))
            ->whereNotExists(static fn (Builder $query) => $query
                ->selectRaw('1')
                ->from($table, 'earlier')
                ->whereColumn('earlier.process_key', "{$table}.process_key")
                ->whereColumn('earlier.id', '<', "{$table}.id")
                ->whereNull('earlier.applied_at'))
            ->when($tenant !== null, static fn (Builder $query) => $query->where('tenant_id', $tenant?->toString()))
            ->orderBy('id');
    }

    /**
     * @param  object{id: int|string, effect_key: non-empty-string, process_key: string, tenant_id: non-empty-string, correlation_id: non-empty-string, effect_class: string, effect: string, attempts: int|string}  $row
     */
    private function recordFailure(object $row, Throwable $failure): ?EffectParked
    {
        $this->failures[] = $failure;

        $id = (int) $row->id;
        $attempts = (int) $row->attempts + 1;
        $error = TenantStampedOutboxRepository::describe($failure);
        $now = Date::now();
        $parked = $this->policy->parksAfter($attempts);

        $this->connection->table(DatabaseProcessStateStore::EFFECTS_TABLE)->where('id', $id)->update([
            'attempts' => $attempts,
            'last_error' => $error,
            'available_at' => $parked ? null : $now->copy()->addSeconds($this->policy->delayAfter($attempts)),
            'parked_at' => $parked ? $now : null,
        ]);

        $context = [
            'effect_id' => $id,
            'effect_class' => $row->effect_class,
            'process_key' => $row->process_key,
            'tenant_id' => $row->tenant_id,
            'correlation_id' => $row->correlation_id,
            'attempts' => $attempts,
            'error' => $error,
        ];

        if (! $parked) {
            $this->logger->warning('A saga\'s effect failed and will be retried; later effects of its process wait for it.', $context);

            return null;
        }

        $this->logger->error('A saga\'s effect failed on every attempt and is parked; later effects of its process wait for it.', $context);

        return new EffectParked($id, $row->tenant_id, $row->process_key, $row->effect_class, $attempts, $error);
    }

    /**
     * Applies the effect in its process's tenant and correlation.
     *
     * @param  non-empty-string  $key
     * @param  non-empty-string  $tenant
     * @param  non-empty-string  $correlation
     * @return ?string the refusal's message when the aggregate refused the command, otherwise null
     */
    private function apply(int $id, string $key, string $tenant, string $correlation, object $effect): ?string
    {
        try {
            $this->tenants->within(TenantId::fromString($tenant), fn () => $this->correlations->within(
                CorrelationId::fromString($correlation),
                fn () => $this->applier->applyOne($effect, $key),
            ));

            return null;
        } catch (DomainException $refusal) {
            if (! $effect instanceof AddressedCommand) {
                throw $refusal;
            }

            $this->logger->warning('A saga\'s command was refused by its aggregate and set aside.', [
                'effect_id' => $id,
                'effect_class' => $effect->command::class,
                'target' => $effect->target->toString(),
                'tenant_id' => $tenant,
                'correlation_id' => $correlation,
                'refusal' => $refusal->getMessage(),
            ]);

            return $refusal->getMessage();
        }
    }
}
