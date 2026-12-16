<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery;

use EventSauce\EventSourcing\Header;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\EventSourcing\MessageStoreFactory;
use JoelButcher\Billing\Laravel\Process\DatabaseProcessStateStore;
use Psl\Vec;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What an operator needs when delivery stalls: the parked messages and effects, a retry and a
 * discard for each, and the figures that show a stall before anything is parked.
 *
 * Retrying is safe: every consumer tolerates redelivery, and an effect is marked applied in the
 * transaction that applies it. A retried item gets the policy's full number of attempts again.
 *
 * Discarding is a business decision, not a cleanup. A discarded message never reaches the
 * projections, reactors or sagas; a discarded effect is never applied, and the saga that decided it
 * waits for an outcome that will not come. Both are logged.
 */
final readonly class ParkedWork
{
    public function __construct(
        private ConnectionInterface $connection,
        private LoggerInterface $logger,
    ) {}

    /**
     * Every parked message and effect, oldest first, for one tenant or for all.
     *
     * @return list<ParkedItem>
     */
    public function parked(?TenantId $tenant = null): array
    {
        $messages = $this->messages()
            ->where('consumed', false)
            ->whereNotNull('parked_at')
            ->when($tenant !== null, static fn (Builder $query) => $query->where('tenant_id', $tenant?->toString()))
            ->orderBy('id')
            ->get(['id', 'tenant_id', 'payload', 'attempts', 'parked_at', 'last_error']);

        $effects = $this->effects()
            ->whereNull('applied_at')
            ->whereNotNull('parked_at')
            ->when($tenant !== null, static fn (Builder $query) => $query->where('tenant_id', $tenant?->toString()))
            ->orderBy('id')
            ->get(['id', 'tenant_id', 'process_key', 'effect_class', 'attempts', 'parked_at', 'last_error']);

        return [
            ...Vec\map($messages->all(), self::message(...)),
            ...Vec\map($effects->all(), self::effect(...)),
        ];
    }

    /**
     * One message or effect, parked or not, or null when there is no such row.
     *
     * @param  ParkedItem::MESSAGE|ParkedItem::EFFECT  $kind
     */
    public function find(string $kind, int $id): ?ParkedItem
    {
        $row = $kind === ParkedItem::MESSAGE
            ? $this->messages()->where('id', $id)->first(['id', 'tenant_id', 'payload', 'attempts', 'parked_at', 'last_error'])
            : $this->effects()->where('id', $id)->first(['id', 'tenant_id', 'process_key', 'effect_class', 'attempts', 'parked_at', 'last_error']);

        if ($row === null) {
            return null;
        }

        return $kind === ParkedItem::MESSAGE ? self::message($row) : self::effect($row);
    }

    /**
     * Unparks a message or effect so the next relay or drain tries it again, with a fresh count of
     * attempts. Its last error is kept until it succeeds.
     *
     * @param  ParkedItem::MESSAGE|ParkedItem::EFFECT  $kind
     * @return bool whether a parked row was found and unparked
     */
    public function retry(string $kind, int $id): bool
    {
        $unparked = $this->pending($kind)
            ->where('id', $id)
            ->whereNotNull('parked_at')
            ->update(['parked_at' => null, 'available_at' => null, 'attempts' => 0]);

        if ($unparked > 0) {
            $this->logger->info("A parked billing {$kind} was released for retry.", ["{$kind}_id" => $id]);
        }

        return $unparked > 0;
    }

    /**
     * Unparks every parked message and effect, for one tenant or for all.
     *
     * @return int how many were unparked
     */
    public function retryAll(?TenantId $tenant = null): int
    {
        $unparked = 0;

        foreach ([ParkedItem::MESSAGE, ParkedItem::EFFECT] as $kind) {
            $unparked += $this->pending($kind)
                ->whereNotNull('parked_at')
                ->when($tenant !== null, static fn (Builder $query) => $query->where('tenant_id', $tenant?->toString()))
                ->update(['parked_at' => null, 'available_at' => null, 'attempts' => 0]);
        }

        if ($unparked > 0) {
            $this->logger->info('Parked billing messages and effects were released for retry.', ['count' => $unparked, 'tenant_id' => $tenant?->toString()]);
        }

        return $unparked;
    }

    /**
     * Gives up on a parked message or effect for good, recording why. Later rows it held back are
     * released, and go ahead without it.
     *
     * @param  ParkedItem::MESSAGE|ParkedItem::EFFECT  $kind
     * @return bool whether a parked row was found and discarded
     */
    public function discard(string $kind, int $id, string $reason): bool
    {
        $why = 'Discarded by an operator'.($reason === '' ? '.' : ": {$reason}");

        $parked = $this->pending($kind)->where('id', $id)->whereNotNull('parked_at');
        $lastError = (clone $parked)->value('last_error');

        $discarded = $parked->update($kind === ParkedItem::MESSAGE
            ? ['consumed' => true, 'last_error' => $why."\n".(is_string($lastError) ? $lastError : '')]
            : ['applied_at' => Date::now(), 'refusal' => $why]);

        if ($discarded > 0) {
            $this->logger->warning("A parked billing {$kind} was discarded and will never be delivered.", ["{$kind}_id" => $id, 'reason' => $reason]);
        }

        return $discarded > 0;
    }

    /**
     * The figures that show a stall: how much is waiting, how long the oldest has waited, and how
     * much is backing off or parked. Ages are in whole seconds, null when nothing is waiting.
     *
     * @return array{messages: array{pending: int, backing_off: int, parked: int, oldest_age_seconds: ?int}, effects: array{pending: int, backing_off: int, parked: int, oldest_age_seconds: ?int}}
     */
    public function status(?TenantId $tenant = null): array
    {
        $now = Date::now();
        $scoped = static fn (Builder $query): Builder => $query->when($tenant !== null, static fn (Builder $q) => $q->where('tenant_id', $tenant?->toString()));

        $messages = $scoped($this->pending(ParkedItem::MESSAGE));
        $effects = $scoped($this->pending(ParkedItem::EFFECT));

        $oldestMessage = (clone $messages)->orderBy('id')->value('payload');
        $oldestEffect = (clone $effects)->orderBy('id')->value('created_at');

        return [
            'messages' => [
                'pending' => (clone $messages)->count(),
                'backing_off' => (clone $messages)->whereNull('parked_at')->where('available_at', '>', $now)->count(),
                'parked' => (clone $messages)->whereNotNull('parked_at')->count(),
                'oldest_age_seconds' => self::ageOf(is_string($oldestMessage) ? self::recordedAt($oldestMessage) : null, $now),
            ],
            'effects' => [
                'pending' => (clone $effects)->count(),
                'backing_off' => (clone $effects)->whereNull('parked_at')->where('available_at', '>', $now)->count(),
                'parked' => (clone $effects)->whereNotNull('parked_at')->count(),
                'oldest_age_seconds' => self::ageOf(is_string($oldestEffect) ? self::parse($oldestEffect) : null, $now),
            ],
        ];
    }

    /**
     * @param  ParkedItem::MESSAGE|ParkedItem::EFFECT  $kind
     */
    private function pending(string $kind): Builder
    {
        return $kind === ParkedItem::MESSAGE
            ? $this->messages()->where('consumed', false)
            : $this->effects()->whereNull('applied_at');
    }

    private function messages(): Builder
    {
        return $this->connection->table(MessageStoreFactory::OUTBOX_TABLE);
    }

    private function effects(): Builder
    {
        return $this->connection->table(DatabaseProcessStateStore::EFFECTS_TABLE);
    }

    private static function message(object $row): ParkedItem
    {
        /** @var object{id: int|string, tenant_id: ?string, payload: string, attempts: int|string, parked_at: ?string, last_error: ?string} $row */
        $payload = json_decode($row->payload, true);
        $headers = is_array($payload) && is_array($payload['headers'] ?? null) ? $payload['headers'] : [];
        $type = $headers[Header::EVENT_TYPE] ?? null;
        $stream = $headers[Header::AGGREGATE_ROOT_ID] ?? null;

        return new ParkedItem(
            ParkedItem::MESSAGE,
            (int) $row->id,
            $row->tenant_id,
            is_string($type) ? $type : 'unknown',
            is_string($stream) ? $stream : null,
            (int) $row->attempts,
            $row->parked_at,
            $row->last_error,
        );
    }

    private static function effect(object $row): ParkedItem
    {
        /** @var object{id: int|string, tenant_id: ?string, process_key: string, effect_class: string, attempts: int|string, parked_at: ?string, last_error: ?string} $row */
        return new ParkedItem(
            ParkedItem::EFFECT,
            (int) $row->id,
            $row->tenant_id,
            $row->effect_class,
            $row->process_key,
            (int) $row->attempts,
            $row->parked_at,
            $row->last_error,
        );
    }

    private static function recordedAt(string $payload): ?Carbon
    {
        $decoded = json_decode($payload, true);
        $recorded = is_array($decoded) && is_array($decoded['headers'] ?? null) ? ($decoded['headers'][Header::TIME_OF_RECORDING] ?? null) : null;

        return is_string($recorded) ? self::parse($recorded) : null;
    }

    private static function parse(string $moment): ?Carbon
    {
        try {
            return Date::parse($moment);
        } catch (Throwable) {
            return null;
        }
    }

    private static function ageOf(?Carbon $since, Carbon $now): ?int
    {
        return $since === null ? null : max(0, (int) $since->diffInSeconds($now, false));
    }
}
