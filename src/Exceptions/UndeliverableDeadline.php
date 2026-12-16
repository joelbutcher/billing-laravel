<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when a deadline is scheduled that could not be delivered back to a saga.
 *
 * A firing goes back to the process that asked for it, never straight to an aggregate, so the
 * scheduler needs a DeadlineFired to deliver and the process to deliver it to. Schedule deadlines
 * from a saga's effects, or inside DatabaseDeadlineScheduler::forProcess().
 */
final class UndeliverableDeadline extends LogicException implements BillingException
{
    public static function notAFiring(string $deadline, string $class): self
    {
        return new self("Deadline \"{$deadline}\" was scheduled with a {$class}; only a DeadlineFired can be delivered back to a saga.");
    }

    public static function outsideAnyProcess(string $deadline): self
    {
        return new self("Deadline \"{$deadline}\" was scheduled outside any process, so its firing would reach no saga.");
    }
}
