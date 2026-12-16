<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Ports;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use JoelButcher\Billing\Laravel\Tests\Feature\Delivery\MultiTenant;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class MultiTenantIdempotencyGuardTest extends TestCase
{
    use MultiTenant;

    public function test_a_claim_outside_any_tenant_is_refused_and_claims_nothing(): void
    {
        $guard = $this->resolve(IdempotencyGuard::class);

        try {
            $guard->claim(IdempotencyKey::fromString('webhook:acme:evt_1'));
            self::fail('A claim outside any tenant should be refused in multi-tenant mode.');
        } catch (MissingTenantContext) {
        }

        self::assertSame(0, DB::table('billing_idempotency_keys')->count());
    }

    public function test_a_claim_inside_a_tenant_records_it(): void
    {
        $guard = $this->resolve(IdempotencyGuard::class);

        $this->resolve(TenantContext::class)->within(
            TenantId::fromString('tenant-1'),
            static fn (): bool => $guard->claim(IdempotencyKey::fromString('webhook:acme:evt_2')),
        );

        self::assertSame('tenant-1', DB::table('billing_idempotency_keys')->where('key', 'webhook:acme:evt_2')->value('tenant_id'));
    }

    public function test_the_key_is_global_across_tenants(): void
    {
        $guard = $this->resolve(IdempotencyGuard::class);
        $tenants = $this->resolve(TenantContext::class);
        $key = IdempotencyKey::fromString('webhook:acme:evt_3');

        self::assertTrue($tenants->within(TenantId::fromString('tenant-1'), static fn (): bool => $guard->claim($key)));
        self::assertFalse($tenants->within(TenantId::fromString('tenant-2'), static fn (): bool => $guard->claim($key)));
    }
}
