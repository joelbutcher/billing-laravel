<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when a saga decides an effect that cannot be stored, such as a notification holding a
 * closure or an anonymous class.
 *
 * The effect is written in the same transaction as the saga's state, so the whole save rolls back
 * and nothing the message decided is kept. Make the notification a plain, serializable class.
 */
final class UnencodableEffect extends LogicException implements BillingException
{
    public static function for(string $class, string $reason): self
    {
        return new self("A {$class} effect cannot be stored: {$reason}.");
    }
}
