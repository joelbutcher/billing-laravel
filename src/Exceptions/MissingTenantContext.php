<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown in multi-tenant mode when work that needs a tenant runs outside one.
 *
 * Every entry point (a request, a job, a relayed message, an effect row) sets the tenant from its
 * own data before doing any work. Reaching this means one of them did not, and recording a message
 * under a guessed tenant would file it in someone else's books.
 */
final class MissingTenantContext extends LogicException implements BillingException
{
    public static function outsideAnyTenant(): self
    {
        return new self(
            'No tenant is set. In multi-tenant mode, run the work inside TenantContext::within() '
            .'or behind the SeedBillingContext middleware.',
        );
    }
}
