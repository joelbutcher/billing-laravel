<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature;

use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\BillingServiceProvider;
use JoelButcher\Billing\Laravel\Context\SingleTenantResolver;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Context\TenantResolver;
use JoelButcher\Billing\Laravel\Exceptions\TenantResolverNotBound;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class ServiceProviderTest extends TestCase
{
    public function test_the_config_is_merged_with_its_defaults(): void
    {
        self::assertSame(7, config('billing.windows.payment'));
        self::assertSame('auto', config('billing.outbox.apply'));
    }

    public function test_single_tenant_mode_binds_the_single_tenant_resolver(): void
    {
        self::assertInstanceOf(SingleTenantResolver::class, $this->resolve(TenantResolver::class));
        self::assertTrue($this->resolve(TenantContext::class)->current()->equals(TenantId::single()));
    }

    public function test_multi_tenant_mode_refuses_to_boot_without_a_tenant_resolver(): void
    {
        config()->set('billing.tenancy.mode', 'multi');
        $this->application()->offsetUnset(TenantResolver::class);

        $this->expectException(TenantResolverNotBound::class);

        new BillingServiceProvider($this->application())->boot();
    }
}
