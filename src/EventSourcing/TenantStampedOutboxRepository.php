<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing;

use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use EventSauce\MessageOutbox\IlluminateOutbox\IlluminateOutboxRepository;
use Generator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Laravel\Delivery\Events\MessageParked;
use JoelButcher\Billing\Laravel\Delivery\FailurePolicy;
use Psl\Json;
use Psl\Str;
use Psl\Type;
use Psl\Vec;
use Throwable;

/**
 * EventSauce's Illuminate outbox, writing each row's `tenant_id` and `stream` from the message's
 * headers and reading batches in the order the messages were recorded.
 *
 * The insert stamps the tenant, so an operator can see whose messages are waiting without decoding
 * the payloads, and the stream, so a failing message holds back only its own stream. retrieveBatch()
 * orders by id: without it PostgreSQL returns pending rows in heap order, which stops matching
 * recording order once consumed rows are cleaned up and their space is reused, and a projector would
 * then see `billing.order.placed` before the `billing.order.drafted` it updates. Marking consumed and cleaning up are
 * EventSauce's own.
 *
 * A batch holds only what may be delivered now: no parked message, no message still backing off
 * after a failure, and no message recorded on the same stream after either of those.
 */
final class TenantStampedOutboxRepository extends IlluminateOutboxRepository
{
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly string $tableName,
        private readonly MessageSerializer $serializer,
    ) {
        parent::__construct($connection, $tableName, $serializer);
    }

    /**
     * The stream a message's headers name, hashed to a fixed width: its tenant, aggregate-id type and
     * aggregate id. Null when the message names no aggregate, and such a message is ordered with
     * nothing else.
     *
     * The hash is stored on pending rows, so it must not change.
     *
     * @param  array<array-key, mixed>  $headers
     */
    public static function streamOf(array $headers): ?string
    {
        $id = $headers[Header::AGGREGATE_ROOT_ID] ?? null;

        if (! is_string($id) || $id === '') {
            return null;
        }

        $parts = [
            is_string($headers[MessageHeaders::TENANT_ID] ?? null) ? $headers[MessageHeaders::TENANT_ID] : '',
            is_string($headers[Header::AGGREGATE_ROOT_ID_TYPE] ?? null) ? $headers[Header::AGGREGATE_ROOT_ID_TYPE] : '',
            $id,
        ];

        return hash('sha256', Str\join(Vec\map($parts, static fn (string $part): string => Str\length($part).':'.$part), '|'));
    }

    public function persist(Message ...$messages): void
    {
        if ($messages === []) {
            return;
        }

        $this->connection->table($this->tableName)->insert(Vec\map(
            $messages,
            function (Message $message): array {
                $serialized = $this->serializer->serializeMessage($message);

                return [
                    'payload' => Json\encode($serialized),
                    'tenant_id' => self::tenantOf($message),
                    'stream' => self::streamOf(is_array($serialized['headers'] ?? null) ? $serialized['headers'] : []),
                ];
            },
        ));
    }

    /**
     * The oldest messages that may be delivered now, at most $batchSize of them, oldest first.
     *
     * A row that no longer decodes throws here; the relay reads deliverableRows() and decode()
     * instead, so such a row is recorded as a failure rather than stopping the batch.
     *
     * @return Generator<int, Message>
     */
    public function retrieveBatch(int $batchSize): Generator
    {
        foreach ($this->deliverableRows($batchSize) as $row) {
            yield $this->decode($row);
        }
    }

    /**
     * The stored rows of the oldest messages that may be delivered now, oldest first: not parked,
     * not backing off, and not recorded on a stream after one that is.
     *
     * @return list<object{id: int|string, payload: string, stream: ?string, tenant_id: ?string}>
     */
    public function deliverableRows(int $batchSize): array
    {
        $now = Date::now();
        $table = $this->tableName;

        /** @var list<object{id: int|string, payload: string, stream: ?string, tenant_id: ?string}> */
        return $this->connection->table($table)
            ->where('consumed', false)
            ->whereNull('parked_at')
            ->where(static fn (Builder $query) => $query->whereNull('available_at')->orWhere('available_at', '<=', $now))
            ->whereNotExists(static fn (Builder $query) => $query
                ->selectRaw('1')
                ->from($table, 'blocking')
                ->whereColumn('blocking.stream', "{$table}.stream")
                ->whereColumn('blocking.id', '<', "{$table}.id")
                ->where('blocking.consumed', false)
                ->where(static fn (Builder $blocking) => $blocking
                    ->whereNotNull('blocking.parked_at')
                    ->orWhere('blocking.available_at', '>', $now)))
            ->orderBy('id')
            ->limit($batchSize)
            ->get(['id', 'payload', 'stream', 'tenant_id'])
            ->all();
    }

    /**
     * The message a stored row holds, carrying its outbox id.
     *
     * @param  object{id: int|string, payload: string}  $row
     *
     * @throws Throwable when the payload no longer decodes, such as after a deploy removed its event class
     */
    public function decode(object $row): Message
    {
        $payload = Type\dict(Type\string(), Type\mixed())->coerce(Json\decode($row->payload));

        return $this->serializer
            ->unserializePayload($payload)
            ->withHeader(self::ILLUMINATE_OUTBOX_MESSAGE_ID, (int) $row->id);
    }

    /**
     * Records a failed delivery: one more attempt, the error, and either the back-off before the
     * next attempt or, when that was the last attempt allowed, the parking.
     *
     * Works from the stored row, so a message that cannot be decoded is recorded too.
     *
     * @param  object{id: int|string, payload: string, tenant_id: ?string}  $row
     * @return ?MessageParked the event to dispatch when the message is now parked
     */
    public function recordFailure(object $row, Throwable $failure, FailurePolicy $policy): ?MessageParked
    {
        $id = (int) $row->id;
        $recorded = $this->connection->table($this->tableName)->where('id', $id)->value('attempts');
        $attempts = (is_numeric($recorded) ? (int) $recorded : 0) + 1;
        $error = self::describe($failure);
        $now = Date::now();
        $parked = $policy->parksAfter($attempts);

        $this->connection->table($this->tableName)->where('id', $id)->update([
            'attempts' => $attempts,
            'last_error' => $error,
            'available_at' => $parked ? null : $now->copy()->addSeconds($policy->delayAfter($attempts)),
            'parked_at' => $parked ? $now : null,
        ]);

        if (! $parked) {
            return null;
        }

        $headers = self::headersOf($row->payload);

        return new MessageParked(
            $id,
            $row->tenant_id,
            self::stringOrNull($headers[Header::EVENT_TYPE] ?? null),
            self::stringOrNull($headers[Header::AGGREGATE_ROOT_ID] ?? null),
            $attempts,
            $error,
        );
    }

    /**
     * The headers of a stored payload as written, without decoding the event, or none when the
     * payload is not the JSON it should be.
     *
     * @return array<array-key, mixed>
     */
    public static function headersOf(string $payload): array
    {
        $decoded = json_decode($payload, true);

        return is_array($decoded) && is_array($decoded['headers'] ?? null) ? $decoded['headers'] : [];
    }

    /**
     * The exception's class and message, as stored in `last_error`, cut to a length any column takes.
     */
    public static function describe(Throwable $failure): string
    {
        return Str\slice($failure::class.': '.$failure->getMessage(), 0, 4000);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function tenantOf(Message $message): ?string
    {
        $tenant = $message->header(MessageHeaders::TENANT_ID);

        return is_string($tenant) ? $tenant : null;
    }
}
