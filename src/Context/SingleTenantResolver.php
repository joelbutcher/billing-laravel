<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Context;

use Illuminate\Http\Request;
use JoelButcher\Billing\Contracts\Shared\TenantId;

/**
 * The resolver bound in single-tenant mode: every request belongs to TenantId::single().
 */
final readonly class SingleTenantResolver implements TenantResolver
{
    public function resolve(Request $request): TenantId
    {
        return TenantId::single();
    }
}
