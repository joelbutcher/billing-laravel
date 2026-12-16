<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when a saga is rebuilt around state of a class it does not keep.
 *
 * Starting the saga fresh instead would forget money it had in flight, so the rebuild refuses.
 * Reaching this means a definition's build closure, or the state mapper behind the store, hands
 * one saga another saga's state.
 */
final class MismatchedSagaState extends LogicException implements BillingException
{
    public static function for(string $saga, string $expected, string $given): self
    {
        return new self("{$saga} keeps {$expected} state, but was rebuilt around a {$given}.");
    }
}
