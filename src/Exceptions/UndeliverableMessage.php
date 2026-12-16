<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when the relay reads a message without the tenant or correlation every stored message
 * carries.
 *
 * Delivering it anyway would run projections, reactors and sagas under whatever context the worker
 * last held, which is another run's. Reaching this means a message was stored outside the
 * repositories' decorator chain.
 */
final class UndeliverableMessage extends LogicException implements BillingException
{
    public static function missingHeader(string $header, string $event): self
    {
        return new self("A {$event} message was relayed without its `{$header}` header.");
    }
}
