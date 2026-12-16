<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\IdEncoding\IdEncoder;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;

/**
 * Writes a stream's `aggregate_root_id` column as `{length}:{tenant}:{id}`, with the current
 * tenant, so every stream belongs to exactly one tenant.
 *
 * Stream ids are the consumer's own strings, and the adapter derives some of them, such as
 * `balance-{customerId}`, so two tenants can name the same stream. Keyed by tenant, their events
 * never share a stream: reading under one tenant never returns another's events, and the unique
 * `(aggregate_root_id, version)` constraint guards each tenant's stream on its own. The tenant's
 * length comes first, so no tenant name can be chosen to collide with another tenant's key.
 *
 * Only the column changes. The stored payload keeps the bare id in its `__aggregate_root_id`
 * header, so the messages themselves are exactly what the core serializes.
 */
final readonly class TenantScopedIdEncoder implements IdEncoder
{
    public function __construct(
        private TenantContext $tenants,
    ) {}

    /**
     * @throws MissingTenantContext in multi-tenant mode outside any tenant
     */
    public function encodeId(AggregateRootId|string $id): string
    {
        return self::for($this->tenants->current(), $id instanceof AggregateRootId ? $id->toString() : $id);
    }

    /**
     * The column value of the tenant's stream with this id. Use it to filter `billing_events` by
     * stream.
     */
    public static function for(TenantId $tenant, string $id): string
    {
        $name = $tenant->toString();

        return strlen($name).':'.$name.':'.$id;
    }
}
