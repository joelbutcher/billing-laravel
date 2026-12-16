<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;
use Psl\Str;

/**
 * Thrown on boot in the production environment when a provider is configured with
 * `'verifier' => false`. Anyone could then post that provider's webhooks and move money, so
 * configure a VerifiesWebhookSignature, such as HmacWebhookSignature, for it instead.
 */
final class UnsignedWebhooksInProduction extends LogicException implements BillingException
{
    /**
     * @param  non-empty-list<string>  $providers
     */
    public static function for(array $providers): self
    {
        return new self(
            'Webhook verification is switched off for '.Str\join($providers, ', ').' in production. '
            .'Configure a verifier for each instead of `\'verifier\' => false`.',
        );
    }
}
