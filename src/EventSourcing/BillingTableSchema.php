<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing;

use EventSauce\EventSourcing\Header;
use EventSauce\MessageRepository\TableSchema\TableSchema;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;

/**
 * The columns of the `billing_events` table.
 *
 * Besides EventSauce's own columns, it copies three headers out of the payload so the store can be
 * filtered without decoding JSON: `tenant_id`, `correlation_id`, and the time of recording as
 * `recorded_at`. The payload stays the source of truth; the columns are copies of it.
 */
final readonly class BillingTableSchema implements TableSchema
{
    public function incrementalIdColumn(): string
    {
        return 'id';
    }

    public function eventIdColumn(): string
    {
        return 'event_id';
    }

    public function aggregateRootIdColumn(): string
    {
        return 'aggregate_root_id';
    }

    public function versionColumn(): string
    {
        return 'version';
    }

    public function payloadColumn(): string
    {
        return 'payload';
    }

    /**
     * @return array<string, string>
     */
    public function additionalColumns(): array
    {
        return [
            'tenant_id' => MessageHeaders::TENANT_ID,
            'correlation_id' => MessageHeaders::CORRELATION_ID,
            'recorded_at' => Header::TIME_OF_RECORDING,
        ];
    }
}
