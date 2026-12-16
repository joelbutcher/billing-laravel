<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd;

use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Ordering\Command\AddOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Command\PlaceOrder;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Gateways\Checkout\ChargeCard;
use JoelButcher\Billing\Laravel\Gateways\Checkout\CheckoutRefused;
use JoelButcher\Billing\Laravel\Ordering\FulfilOrder;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Option\None;
use Superscript\Monads\Result\Result;

/**
 * Places orders and pays them by card through the fake card provider in `$card`, settling after
 * each step. The using test case relays with InteractsWithBilling and fakes the relay and
 * drain jobs, and declares `$card`.
 */
trait ChecksOut
{
    /**
     * Places a £125.00 order: a £100.00 plan plus a £10.00 levy, and a £15.00 commission. Unless told
     * not to, it then settles, so the order's allocation is open and its sagas are waiting.
     */
    protected function placeOrder(string $order = 'ord-1', bool $settle = true): OrderId
    {
        $id = OrderId::fromString($order);
        $bus = $this->resolve(CommandBus::class);
        $now = Instants::now($this->resolve(ClockInterface::class));

        $this->inBillingContext(static function () use ($bus, $id, $now): void {
            $bus->dispatch(AddressedCommand::of($id, new DraftOrder($id, CustomerId::fromString('cus-1'), OrderOrigin::Checkout, Currency::of('GBP'))));
            $bus->dispatch(AddressedCommand::of($id, new AddOrderLine(new OrderLine(
                LineId::fromString('plan'),
                new None,
                'Annual plan',
                1,
                Money::of('100.00', 'GBP'),
                [],
                [new TaxLine('LEVY', 'Levy', TaxTreatment::Exclusive, Money::of('10.00', 'GBP'))],
                Money::of('110.00', 'GBP'),
            ))));
            $bus->dispatch(AddressedCommand::of($id, new AddOrderLine(new OrderLine(
                LineId::fromString('commission'),
                new None,
                'Arrangement commission',
                1,
                Money::of('15.00', 'GBP'),
                [],
                [],
                Money::of('15.00', 'GBP'),
            ))));
            $bus->dispatch(AddressedCommand::of($id, new PlaceOrder($now)));
        });

        if ($settle) {
            $this->settle();
        }

        return $id;
    }

    /**
     * Completes a paid order, as an application does once it has fulfilled it, and settles.
     */
    protected function completeOrder(OrderId $order): void
    {
        $fulfil = $this->resolve(FulfilOrder::class);

        $this->inBillingContext(static fn () => $fulfil->complete($order)->unwrap());
        $this->settle();
    }

    /**
     * @return Result<PaymentId, CheckoutRefused>
     */
    protected function chargeCard(OrderId $order, string $amount): Result
    {
        $result = $this->resolve(ChargeCard::class)->charge(
            $order,
            Money::of($amount, 'GBP'),
            $this->card->provider(),
            new ExternalRef($this->card->provider(), 'card', 'tok_visa'),
        );

        $this->settle();

        return $result;
    }

    /**
     * Charges the card and has the provider report that the charge succeeded.
     */
    protected function payByCard(OrderId $order, string $amount): PaymentId
    {
        $payment = $this->chargeCard($order, $amount)->unwrap();
        $this->card->succeed($payment);
        $this->settle();

        return $payment;
    }
}
