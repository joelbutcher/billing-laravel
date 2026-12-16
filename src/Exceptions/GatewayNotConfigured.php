<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use JoelButcher\Billing\Contracts\Shared\Provider;
use LogicException;

/**
 * Thrown when a flow asks for a capability, or a webhook translator, that
 * `billing.gateways` does not give the provider.
 *
 * You choose which capabilities each provider has, so asking for one it lacks is a wiring mistake,
 * not an outcome to handle. If a flow needs to know what a provider can do, give it the capability
 * in config rather than checking the provider's name.
 */
final class GatewayNotConfigured extends LogicException implements BillingException
{
    public static function capability(string $capability, Provider $provider): self
    {
        return new self("No {$capability} adapter is configured for the provider \"{$provider->toString()}\" in billing.gateways.");
    }

    public static function translator(Provider $provider): self
    {
        return new self("No webhook translator is configured for the provider \"{$provider->toString()}\" in billing.gateways.");
    }
}
