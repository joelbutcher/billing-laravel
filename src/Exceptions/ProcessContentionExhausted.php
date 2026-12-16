<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use RuntimeException;

/**
 * Thrown when a process lost the compare-and-set on every attempt the runner allows.
 *
 * Losing once is ordinary: another worker advanced the saga first, and the runner handles the
 * message again from the state that won. Losing every time means something keeps writing the same
 * process, and dropping the message silently could lose money the saga was moving, so it is raised
 * instead. The relay leaves the message pending and delivers it again on its next run.
 */
final class ProcessContentionExhausted extends RuntimeException implements BillingException
{
    public static function after(int $attempts, string $clash): self
    {
        return new self("Gave up after {$attempts} attempts: {$clash}");
    }
}
