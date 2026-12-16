<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Brick\Money\Money;
use Illuminate\Foundation\Application;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsInstantCharge;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Gateways\Checkout\ChargeCard;
use JoelButcher\Billing\Laravel\Gateways\Checkout\CheckoutRefused;
use JoelButcher\Billing\Laravel\Tests\Feature\Reactors\ReactorTestCase;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeInstantChargeGateway;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Result\Result;

/**
 * Configures a card provider, `acme`, backed by the core's fake instant-charge gateway and
 * translated by AcmeTranslator.
 */
abstract class GatewayTestCase extends ReactorTestCase
{
    protected FakeInstantChargeGateway $acme;

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('billing.gateways', [
            'acme' => [
                'capabilities' => [SupportsInstantCharge::class => FakeInstantChargeGateway::class],
                'translator' => AcmeTranslator::class,
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = new FakeInstantChargeGateway(Provider::fromString('acme'));
        $this->application()->instance(FakeInstantChargeGateway::class, $this->acme);
    }

    /**
     * Places a £100.00 order and charges it by card. The fake gateway acknowledges the first
     * charge with the reference `charge_1`.
     */
    protected function chargedOrder(string $order = 'ord-1', string $tenant = 'tenant-1', string $correlation = 'corr-1'): PaymentId
    {
        $id = $this->draft($order, $tenant, $correlation);
        $this->place($id, $tenant, $correlation);
        $this->settle();

        return $this->charge($id, $tenant)->unwrap();
    }

    /**
     * @return Result<PaymentId, CheckoutRefused>
     */
    protected function charge(OrderId $order, string $tenant = 'tenant-1'): Result
    {
        $checkout = $this->resolve(ChargeCard::class);

        return $this->as($tenant, 'corr-checkout', static fn () => $checkout->charge(
            $order,
            Money::of('100.00', 'GBP'),
            Provider::fromString('acme'),
            new ExternalRef(Provider::fromString('acme'), 'card', 'tok_visa'),
        ));
    }

    /**
     * @param  non-empty-string  $eventId
     * @return array<string, mixed>
     */
    protected static function succeeded(string $eventId, string $charge = 'charge_1'): array
    {
        return ['id' => $eventId, 'type' => 'charge.succeeded', 'charge_id' => $charge, 'amount' => 10000, 'currency' => 'GBP'];
    }

    /**
     * @param  non-empty-string  $eventId
     */
    protected function event(string $eventId, string $charge = 'charge_1'): RawGatewayEvent
    {
        return new RawGatewayEvent(
            Provider::fromString('acme'),
            $eventId,
            'charge.succeeded',
            self::succeeded($eventId, $charge),
            Instants::now($this->resolve(ClockInterface::class)),
        );
    }
}
