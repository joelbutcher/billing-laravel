<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayEventTranslator;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\Exceptions\GatewayNotConfigured;
use JoelButcher\Billing\Laravel\Exceptions\MisconfiguredGateway;

/**
 * Finds the webhook translator configured for a provider, as `billing.gateways.{provider}.translator`.
 *
 * A translator is the only place a provider's payload shape appears. It turns a RawGatewayEvent
 * into the AddressedCommands the event implies, looking each provider reference up through
 * GatewayReferences::resolve(). It does not need to claim the provider's event id: the
 * WebhookIngestor does that, in the transaction that applies the commands.
 */
final readonly class Translators
{
    public function __construct(private ConfiguredGatewayRegistry $gateways) {}

    /**
     * @throws GatewayNotConfigured when the provider has no translator
     * @throws MisconfiguredGateway when the configured class is not a GatewayEventTranslator
     */
    public function for(Provider $provider): GatewayEventTranslator
    {
        return $this->gateways->translator($provider);
    }
}
