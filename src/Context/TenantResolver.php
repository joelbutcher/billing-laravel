<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Context;

use Illuminate\Http\Request;
use JoelButcher\Billing\Contracts\Shared\TenantId;

/**
 * Finds the tenant an incoming request belongs to.
 *
 * Bind your own in multi-tenant mode, for example one that reads the signed-in user's account.
 * The SeedBillingContext middleware calls it once per request and runs the request as that tenant.
 */
interface TenantResolver
{
    public function resolve(Request $request): TenantId;
}
