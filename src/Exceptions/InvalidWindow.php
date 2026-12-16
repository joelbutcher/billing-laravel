<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when a saga window in `billing.windows` is missing or is not a whole number of
 * days, so no saga is built with a window nobody chose.
 */
final class InvalidWindow extends LogicException implements BillingException
{
    public static function for(string $name, mixed $value): self
    {
        return new self("billing.windows.{$name} must be a number of days, got ".get_debug_type($value).'.');
    }
}
