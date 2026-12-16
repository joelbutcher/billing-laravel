<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when a process type is built or restored that no saga is registered for.
 *
 * Saved state names its saga only by its ProcessType, so reaching this means a saga was removed
 * from the factory while its processes are still stored, or a key was built by hand with a type
 * nothing runs. The state is left untouched rather than read as some other saga's.
 */
final class UnregisteredSaga extends LogicException implements BillingException
{
    public static function forType(string $type): self
    {
        return new self("No saga is registered for process type \"{$type}\".");
    }
}
