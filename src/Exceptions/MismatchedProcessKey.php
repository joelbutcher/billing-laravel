<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when a process is saved under a key whose ProcessType is not the process's own.
 *
 * Its state would be rebuilt as a different saga on the next load, so nothing is written.
 */
final class MismatchedProcessKey extends LogicException implements BillingException
{
    public static function for(string $processType, string $keyType): self
    {
        return new self("A \"{$processType}\" process cannot be saved under a \"{$keyType}\" key.");
    }
}
