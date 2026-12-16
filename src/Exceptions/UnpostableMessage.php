<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when a message that moves money reaches the ledger poster without the transaction it
 * should carry, such as a succeeded refund whose aggregate produced none. The stream and the
 * message disagree, so posting anything would book a movement the event store does not back.
 */
final class UnpostableMessage extends LogicException implements BillingException
{
    public static function withoutTransaction(string $event, string $stream, string $transaction): self
    {
        return new self("A {$event} message on {$stream} names transaction {$transaction}, but the stream produced no such transaction.");
    }
}
