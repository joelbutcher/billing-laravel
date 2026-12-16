<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when `billing.clock.driver` names a clock the adapter does not ship. It is
 * `carbon` or `brick`; to read the time any other way, bind your own `Psr\Clock\ClockInterface`
 * instead.
 */
final class InvalidClockDriver extends LogicException implements BillingException
{
    public static function named(mixed $driver): self
    {
        $name = is_string($driver) ? "\"{$driver}\"" : get_debug_type($driver);

        return new self("billing.clock.driver is {$name}; expected \"carbon\" or \"brick\".");
    }
}
