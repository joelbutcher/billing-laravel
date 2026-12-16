<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayRegistry;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsInstantCharge;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsRefunds;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\BillingServiceProvider;
use JoelButcher\Billing\Laravel\Exceptions\GatewayNotConfigured;
use JoelButcher\Billing\Laravel\Exceptions\MisconfiguredGateway;
use JoelButcher\Billing\Laravel\Gateways\Translators;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeInstantChargeGateway;

final class ConfiguredGatewayRegistryTest extends GatewayTestCase
{
    public function test_it_resolves_each_capability_for_its_provider(): void
    {
        $registry = $this->resolve(GatewayRegistry::class);

        self::assertSame($this->acme, $registry->forCapability(SupportsInstantCharge::class, Provider::fromString('acme')));
        self::assertInstanceOf(AcmeTranslator::class, $this->resolve(Translators::class)->for(Provider::fromString('acme')));
    }

    public function test_a_capability_a_provider_lacks_is_not_configured(): void
    {
        $this->expectException(GatewayNotConfigured::class);
        $this->expectExceptionMessage(SupportsRefunds::class);

        $this->resolve(GatewayRegistry::class)->forCapability(SupportsRefunds::class, Provider::fromString('acme'));
    }

    public function test_an_adapter_without_its_capability_is_refused_at_boot(): void
    {
        $this->application()->make('config')->set('billing.gateways.acme.capabilities', [
            SupportsRefunds::class => FakeInstantChargeGateway::class,
        ]);

        $this->expectException(MisconfiguredGateway::class);
        $this->expectExceptionMessage(SupportsRefunds::class);

        $this->application()->register(BillingServiceProvider::class, force: true);
    }

    public function test_an_adapter_answering_for_another_provider_is_refused(): void
    {
        $this->application()->instance(FakeInstantChargeGateway::class, new FakeInstantChargeGateway(Provider::fromString('other')));

        $this->expectException(MisconfiguredGateway::class);

        $this->resolve(GatewayRegistry::class)->forCapability(SupportsInstantCharge::class, Provider::fromString('acme'));
    }
}
