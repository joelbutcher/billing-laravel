<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing;

use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use EventSauce\IdEncoding\StringIdEncoder;
use EventSauce\MessageOutbox\IlluminateOutbox\IlluminateTransactionalMessageRepository;
use EventSauce\MessageOutbox\OutboxRepository;
use EventSauce\MessageRepository\IlluminateMessageRepository\IlluminateMessageRepository;
use Illuminate\Database\ConnectionInterface;
use JoelButcher\Billing\Laravel\Context\TenantContext;

/**
 * Builds the event store and its outbox on the billing connection.
 *
 * Every aggregate repository persists through transactional(): each batch of events and its outbox
 * rows commit in one database transaction, so a stored event is always waiting to be relayed and a
 * relayed event is always stored. The relay reads outbox() directly.
 */
final readonly class MessageStoreFactory
{
    public const string EVENTS_TABLE = 'billing_events';

    public const string OUTBOX_TABLE = 'billing_message_outbox';

    public function __construct(
        private ConnectionInterface $connection,
        private MessageSerializer $serializer,
        private TenantContext $tenants,
    ) {}

    /**
     * The `billing_events` store on its own, with no outbox. Ids are written as plain strings,
     * because the package's identifiers are strings rather than UUIDs, and each stream id is
     * keyed by the current tenant through TenantScopedIdEncoder. Event ids stay global.
     */
    public function events(): MessageRepository
    {
        return new IlluminateMessageRepository(
            connection: $this->connection,
            tableName: self::EVENTS_TABLE,
            serializer: $this->serializer,
            tableSchema: new BillingTableSchema,
            aggregateRootIdEncoder: new TenantScopedIdEncoder($this->tenants),
            eventIdEncoder: new StringIdEncoder,
        );
    }

    public function outbox(): TenantStampedOutboxRepository
    {
        return new TenantStampedOutboxRepository($this->connection, self::OUTBOX_TABLE, $this->serializer);
    }

    /**
     * The message repository to bind: events() and outbox() written in one transaction. A failure
     * on either side rolls back both and surfaces as EventSauce's UnableToPersistMessages.
     */
    public function transactional(OutboxRepository $outbox): MessageRepository
    {
        return new IlluminateTransactionalMessageRepository($this->connection, $this->events(), $outbox);
    }
}
