<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when a message reaches the projections without something every stored message carries.
 *
 * The decorator chain stamps an event id and a tenant on every message the repositories record, and
 * every stored message belongs to a stream. Reaching this means a message was built or relayed
 * outside that wiring, and projecting it would either double-count it on redelivery or file it
 * under no tenant.
 */
final class UnprojectableMessage extends LogicException implements BillingException
{
    public static function missingHeader(string $header, string $event): self
    {
        return new self("A {$event} message reached the projections without its `{$header}` header.");
    }

    public static function withoutStream(string $event): self
    {
        return new self("A {$event} message reached the projections without an aggregate root id.");
    }
}
