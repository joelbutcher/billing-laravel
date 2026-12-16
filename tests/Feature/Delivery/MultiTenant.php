<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\TenantResolver;

/**
 * Boots the adapter in multi-tenant mode, so anything that runs outside a tenant fails loudly.
 */
trait MultiTenant
{
    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('billing.tenancy.mode', 'multi');
        $app->singleton(TenantResolver::class, static fn (): TenantResolver => new class implements TenantResolver
        {
            public function resolve(Request $request): TenantId
            {
                return TenantId::fromString('tenant-1');
            }
        });
    }
}
