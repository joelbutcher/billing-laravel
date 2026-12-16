<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use RuntimeException;

/**
 * Thrown by a test's settle() when relaying and draining keep finding work round after round.
 *
 * A flow that never comes to rest is a loop: something keeps queueing messages or deciding effects
 * in answer to its own output. The message names what the last round queued and decided, which is
 * what is going round.
 */
final class BillingDidNotSettle extends RuntimeException implements BillingException
{
    /**
     * @param  list<string>  $events  the event names queued for relay in the last round
     * @param  list<string>  $effects  the effect classes decided in the last round
     */
    public static function after(int $rounds, array $events, array $effects): self
    {
        $recorded = $events === [] ? 'no events' : implode(', ', $events);
        $decided = $effects === [] ? 'no effects' : implode(', ', $effects);

        return new self("Billing did not settle after {$rounds} rounds of relaying and draining. The last round queued {$recorded} for relay, and decided {$decided}.");
    }
}
