<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Ports;

use Illuminate\Database\ConnectionInterface;
use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use Psr\Clock\ClockInterface;

/**
 * Claims idempotency keys in `billing_idempotency_keys`.
 *
 * A claim is one insert that the table's primary key accepts or ignores, so two workers racing on
 * one key cannot both win. Claimed keys are never released.
 *
 * Every claim is made inside a tenant, which it records. Keys are global, not per tenant, because
 * a provider's event id is unique to the provider rather than to a tenant: the WebhookIngestor
 * finds a webhook's tenant from its references first and claims inside it. Keys built from a
 * provider's ids should carry the provider account when tenants have accounts of their own.
 */
final readonly class DatabaseIdempotencyGuard implements IdempotencyGuard
{
    public function __construct(
        private ConnectionInterface $db,
        private ClockInterface $clock,
        private TenantContext $tenants,
    ) {}

    /**
     * @throws MissingTenantContext in multi-tenant mode outside any tenant
     */
    public function claim(IdempotencyKey $key): bool
    {
        return $this->db->table('billing_idempotency_keys')->insertOrIgnore([
            'key' => $key->toString(),
            'tenant_id' => $this->tenants->current()->toString(),
            'claimed_at' => Instants::toNative(Instants::now($this->clock))->format('Y-m-d H:i:s'),
        ]) === 1;
    }
}
