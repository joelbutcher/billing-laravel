<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when a message is recorded outside any correlation.
 *
 * Every saga routes on the `correlation_id` header, so a message without one could never reach the
 * process that is waiting for it. Seed one per unit of work with CorrelationContext::within() or
 * CorrelationContext::begin(), or put the SeedBillingContext middleware in front of the route.
 */
final class MissingCorrelationContext extends LogicException implements BillingException
{
    public static function outsideAnyCorrelation(): self
    {
        return new self(
            'No correlation is set. Run the work inside CorrelationContext::within(), call '
            .'CorrelationContext::begin() at the start of the unit of work, or use the SeedBillingContext middleware.',
        );
    }
}
