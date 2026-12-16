<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use JoelButcher\Billing\Laravel\Context\TenantResolver;
use LogicException;

/**
 * Thrown on boot when multi-tenant mode is switched on but nothing says how to find a request's
 * tenant. Bind your own TenantResolver in a service provider's register() method.
 */
final class TenantResolverNotBound extends LogicException implements BillingException
{
    public static function inMultiTenantMode(): self
    {
        return new self(
            'billing.tenancy.mode is "multi", but no '.TenantResolver::class.' is bound. '
            .'Bind one that returns the tenant of the current request.',
        );
    }
}
