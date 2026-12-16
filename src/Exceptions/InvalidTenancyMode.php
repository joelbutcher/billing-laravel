<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use InvalidArgumentException;

/**
 * Thrown when billing.tenancy.mode is neither "single" nor "multi".
 */
final class InvalidTenancyMode extends InvalidArgumentException implements BillingException
{
    public static function named(string $mode): self
    {
        return new self(sprintf(
            'billing.tenancy.mode must be "single" or "multi", "%s" given.',
            $mode,
        ));
    }
}
