<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when saga state of a class no mapper is registered for is saved or loaded.
 *
 * Each shipped saga's state has a mapper. Reaching this means a saga was registered without one,
 * and its state would otherwise be stored in a shape nothing can read back.
 */
final class NoStateMapper extends LogicException implements BillingException
{
    public static function for(string $class): self
    {
        return new self("No state mapper is registered for {$class}.");
    }

    public static function mismatch(string $mapperFor, string $given): self
    {
        return new self("The {$mapperFor} mapper was given a {$given} to store.");
    }
}
