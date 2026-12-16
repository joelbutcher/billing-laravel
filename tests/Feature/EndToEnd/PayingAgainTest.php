<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Financing\Command\RecordAdvanceClawback;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Projections\Models\BillingPayment;

/**
 * A paid order that loses its funding is paid again by the customer's next card payment: the
 * order's settlement follows it until the order is final, and allocates that payment to it.
 */
final class PayingAgainTest extends EndToEndTestCase
{
    public function test_a_card_payment_after_a_lost_chargeback_pays_the_order_again(): void
    {
        $order = $this->placeOrder();
        $first = $this->payByCard($order, '125.00');
        self::assertSame(OrderState::Paid->value, $this->orderRow($order->toString())->status);

        self::assertSame(WebhookOutcome::Processed, $this->card->chargeBack($first));
        $this->settle();
        self::assertSame(WebhookOutcome::Processed, $this->card->resolveDispute($first, won: false));
        $this->settle();

        $this->assertRecorded('billing.payment.disputed', static fn (object $event, string $stream): bool => $stream === $first->toString());
        self::assertSame(PaymentState::DisputeLost->value, BillingPayment::query()->findOrFail($first->toString())->status);
        $fallen = $this->orderRow($order->toString());
        self::assertSame(OrderState::Placed->value, $fallen->status);
        self::assertSame(0, $fallen->amount_allocated);

        $second = $this->payByCard($order, '125.00');

        $this->assertRecorded('billing.allocation.recorded', static fn (object $event): bool => $event instanceof AllocationRecorded
            && $event->source->key() === FundingSourceRef::capturedPayment($second->toString())->key()
            && $event->amount->isEqualTo(Money::of('125.00', 'GBP')));
        $this->assertNotRecorded('billing.allocation.overpayment_detected');
        $repaid = $this->orderRow($order->toString());
        self::assertSame(OrderState::Paid->value, $repaid->status);
        self::assertSame(12500, $repaid->amount_allocated);
        $this->assertNoOpenSagas();

        $this->completeOrder($order);
        $this->assertNoOpenSagas();
    }

    public function test_a_chargeback_won_after_the_customer_paid_again_is_an_overpayment(): void
    {
        $order = $this->placeOrder();
        $first = $this->payByCard($order, '125.00');
        $this->card->chargeBack($first);
        $this->settle();
        $this->payByCard($order, '125.00');
        $this->assertNotRecorded('billing.allocation.overpayment_detected');

        self::assertSame(WebhookOutcome::Processed, $this->card->resolveDispute($first, won: true));
        $this->settle();

        $this->assertRecorded('billing.allocation.overpayment_detected');
        self::assertSame(OrderState::Paid->value, $this->orderRow($order->toString())->status);
    }

    public function test_a_card_payment_after_a_lender_clawback_pays_the_order_again(): void
    {
        $order = $this->placeOrder();
        $advance = $this->fundAdvance('125.00', $order);
        $this->onAdvance($advance, new RecordAdvanceClawback($advance, TransactionId::fromString('txn-clawback-1'), Money::of('125.00', 'GBP'), self::lenderRef('clawback', 'claw_1'), $this->now()));
        $this->assertRecorded('billing.order.marked_unpaid');
        self::assertSame(0, $this->orderRow($order->toString())->amount_allocated);

        $this->payByCard($order, '125.00');

        $this->assertNotRecorded('billing.allocation.overpayment_detected');
        $repaid = $this->orderRow($order->toString());
        self::assertSame(OrderState::Paid->value, $repaid->status);
        self::assertSame(12500, $repaid->amount_allocated);
    }

    public function test_a_card_payment_for_an_order_still_paid_is_an_overpayment(): void
    {
        $order = $this->placeOrder();
        $this->payByCard($order, '125.00');

        $this->payByCard($order, '20.00');

        $this->assertRecorded('billing.allocation.overpayment_detected');
        self::assertSame(OrderState::Paid->value, $this->orderRow($order->toString())->status);
        $this->assertNoOpenSagas();
    }

    private function orderRow(string $order): BillingOrder
    {
        return BillingOrder::query()->findOrFail($order);
    }
}
