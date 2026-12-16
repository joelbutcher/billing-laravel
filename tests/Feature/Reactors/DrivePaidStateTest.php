<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Reactors;

use Brick\Money\Currency;
use Brick\Money\Money;
use Illuminate\Contracts\Events\Dispatcher;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRepository;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ordering\Command\AddOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Process\Notification\PaymentChargedBack;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocation;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use Psl\Str;
use Psl\Vec;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Option\None;

final class DrivePaidStateTest extends ReactorTestCase
{
    public function test_a_captured_card_payment_marks_the_order_paid(): void
    {
        $this->paidOrder();

        self::assertContains('billing.order.marked_paid', $this->eventsOn('ord-1'));
        self::assertNotContains('billing.order.marked_partially_paid', $this->eventsOn('ord-1'));

        $order = BillingOrder::query()->findOrFail('ord-1');
        self::assertSame(OrderState::Paid->value, $order->status);
        self::assertSame(10000, $order->amount_allocated);
    }

    public function test_a_part_payment_marks_the_order_partially_paid_and_the_rest_marks_it_paid(): void
    {
        $order = $this->draft('ord-1');
        $this->place($order);
        $this->settle();

        $this->pay($order, 'pay-1', '30.00', 'evt_1');
        self::assertSame(OrderState::PartiallyPaid->value, BillingOrder::query()->findOrFail('ord-1')->status);

        $this->pay($order, 'pay-2', '70.00', 'evt_2');
        self::assertSame(OrderState::Paid->value, BillingOrder::query()->findOrFail('ord-1')->status);
        self::assertSame(['billing.order.marked_partially_paid', 'billing.order.marked_paid'], $this->paidStateEvents('ord-1'));
    }

    public function test_a_refund_s_reversal_does_not_move_a_paid_order_to_partially_paid(): void
    {
        $payment = $this->paidOrder();

        $this->refund($payment, 'refund-1', '40.00', '0.00');

        self::assertSame(['billing.order.marked_paid', 'billing.order.marked_partially_refunded'], $this->paidStateEvents('ord-1'));

        $order = BillingOrder::query()->findOrFail('ord-1');
        self::assertSame(OrderState::PartiallyRefunded->value, $order->status);
        self::assertSame(4000, $order->amount_refunded);
    }

    public function test_refunds_that_add_up_to_the_amount_due_mark_the_order_refunded(): void
    {
        $payment = $this->paidOrder();

        $this->refund($payment, 'refund-1', '40.00', '0.00');
        $this->refund($payment, 'refund-2', '30.00', '40.00');
        self::assertSame(OrderState::PartiallyRefunded->value, BillingOrder::query()->findOrFail('ord-1')->status);

        $this->refund($payment, 'refund-3', '30.00', '70.00');

        self::assertSame(['billing.order.marked_paid', 'billing.order.marked_partially_refunded', 'billing.order.marked_partially_refunded', 'billing.order.marked_refunded'], $this->paidStateEvents('ord-1'));
        $order = BillingOrder::query()->findOrFail('ord-1');
        self::assertSame(OrderState::Refunded->value, $order->status);
        self::assertSame(10000, $order->amount_refunded);
    }

    public function test_a_chargeback_that_took_everything_back_marks_the_order_unpaid(): void
    {
        $payment = $this->paidOrder();

        // The chargeback saga raises the notification once its reversal has been projected.
        BillingAllocation::query()->whereKey('alloc-ord-1')->update(['allocated' => 0]);
        $now = Instants::now($this->resolve(ClockInterface::class));
        $this->as('tenant-1', 'corr-1', fn () => $this->resolve(Dispatcher::class)->dispatch(new PaymentChargedBack(
            $payment,
            [OrderId::fromString('ord-1')],
            Money::of('100.00', 'GBP'),
            Money::of('100.00', 'GBP'),
            $now,
        )));
        $this->settle();

        self::assertSame(['billing.order.marked_paid', 'billing.order.marked_unpaid'], $this->paidStateEvents('ord-1'));
        self::assertSame(OrderState::Placed->value, BillingOrder::query()->findOrFail('ord-1')->status);
    }

    public function test_an_order_placed_with_nothing_to_pay_is_marked_paid_at_placement(): void
    {
        $order = OrderId::fromString('ord-1');
        $this->send(new DraftOrder($order, CustomerId::fromString('cus-1'), OrderOrigin::Checkout, Currency::of('GBP')), $order);
        $this->send(new AddOrderLine(new OrderLine(LineId::fromString('line-1'), new None, 'Free trial', 1, Money::zero('GBP'), [], [], Money::zero('GBP'))), $order);
        $this->place($order);
        $this->settle();

        self::assertSame(['billing.order.marked_paid'], $this->paidStateEvents('ord-1'));
        self::assertSame([], $this->eventsOn('alloc-ord-1'));
    }

    /**
     * Requests a refund of the charge, then has the gateway accept it and pay it out.
     */
    private function refund(PaymentId $payment, string $refund, string $amount, string $alreadyRefunded): void
    {
        $id = RefundId::fromString($refund);
        $charge = new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_'.$payment->toString());

        $this->sendTo($id, new RequestRefund(
            $id,
            RefundedCharge::of($payment, TransactionId::fromString('txn-charge'), $charge),
            Money::of($amount, 'GBP'),
            RefundReason::CustomerRequest,
            new ChargeRefundability(Money::of('100.00', 'GBP'), Money::of($alreadyRefunded, 'GBP')),
            RefundRoute::toGateway(),
        ));
        $this->settle();

        $refunds = $this->resolve(RefundRepository::class);
        $now = Instants::now($this->resolve(ClockInterface::class));

        $this->as('tenant-1', 'corr-1', static function () use ($refunds, $id, $refund, $now): void {
            $aggregate = $refunds->retrieve($id);
            $aggregate->submitToGateway(new GatewayAck(new ExternalRef(Provider::fromString('acme'), 'refund', 're_'.$refund), $now));
            $aggregate->succeed(TransactionId::fromString('txn-'.$refund), $now);
            $refunds->persist($aggregate);
        });
        $this->settle();
    }

    /**
     * @return list<string>
     */
    private function paidStateEvents(string $order): array
    {
        return Vec\filter(
            $this->eventsOn(OrderId::fromString($order)->toString()),
            static fn (string $event): bool => Str\starts_with($event, 'billing.order.marked_'),
        );
    }
}
