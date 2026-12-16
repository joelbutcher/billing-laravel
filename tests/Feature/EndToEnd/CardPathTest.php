<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use Superscript\Monads\Option\Some;

final class CardPathTest extends EndToEndTestCase
{
    public function test_a_card_payment_that_succeeds_pays_the_order(): void
    {
        $order = $this->placeOrder();

        $payment = $this->payByCard($order, '125.00');

        self::assertSame('125.00', (string) $this->card->gateway()->lastCharge()->amount->getAmount());
        $this->assertRecorded('billing.payment.captured', static fn (object $event, string $stream): bool => $stream === $payment->toString());
        $this->assertRecorded('billing.order.marked_paid', static fn (object $event, string $stream): bool => $event instanceof OrderMarkedPaid && $stream === $order->toString());
        $this->assertNoOpenSagas();
    }

    public function test_completing_a_paid_order_closes_its_settlement(): void
    {
        $order = $this->placeOrder();
        $this->payByCard($order, '125.00');

        self::assertSame(1, DB::table('billing_processes')->where('process_type', 'order_settlement')->whereNull('completed_at')->count(), 'A paid order\'s settlement stays open until the order is final.');

        $this->completeOrder($order);

        $this->assertRecorded('billing.order.completed', static fn (object $event, string $stream): bool => $stream === $order->toString());
        self::assertSame(0, DB::table('billing_processes')->where('process_type', 'order_settlement')->whereNull('completed_at')->count());
    }

    public function test_a_failed_card_payment_can_be_retried_and_then_pays(): void
    {
        $order = $this->placeOrder();

        // The provider refuses the first attempt outright.
        $this->card->refuseNext(new GatewayError($this->card->provider(), 'card_declined', 'Your card was declined.', false, new Some('do_not_honor')));
        $refused = $this->chargeCard($order, '125.00');
        self::assertTrue($refused->isErr());

        // The second is accepted, then reported failed by webhook.
        $failed = $this->chargeCard($order, '125.00')->unwrap();
        $this->card->fail($failed, 'insufficient_funds');
        $this->settle();
        $this->assertRecorded('billing.payment.failed', static fn (object $event, string $stream): bool => $event instanceof PaymentFailed
            && $stream === $failed->toString()
            && $event->error->code === 'insufficient_funds');
        $this->assertNotRecorded('billing.order.marked_paid');

        // The third pays.
        $this->payByCard($order, '125.00');

        self::assertCount(3, $this->card->gateway()->charges());
        $this->assertRecorded('billing.order.marked_paid');
        $this->assertNoOpenSagas();
    }
}
