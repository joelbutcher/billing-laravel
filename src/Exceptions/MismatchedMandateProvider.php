<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use LogicException;

/**
 * Thrown when a collection is asked of one provider under a mandate another provider issued.
 *
 * A mandate is the provider's own authority to debit the customer's account, so only the provider
 * that set it up can collect under it. It is refused before the payment is opened, so nothing is
 * recorded and nothing is asked of either provider.
 */
final class MismatchedMandateProvider extends LogicException implements BillingException
{
    public static function for(ExternalRef $mandate, Provider $provider): self
    {
        return new self(
            "The mandate \"{$mandate->id}\" was issued by {$mandate->provider->toString()}, so {$provider->toString()} cannot collect under it.",
        );
    }
}
