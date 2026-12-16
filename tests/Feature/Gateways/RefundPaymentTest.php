<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Refunds\Event\RefundFailed;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use JoelButcher\Billing\Laravel\Gateways\Checkout\AuthorizeCard;
use JoelButcher\Billing\Laravel\Gateways\Checkout\CheckoutRefused;
use JoelButcher\Billing\Laravel\Gateways\Checkout\RefundPayment;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerLine;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Projections\Models\BillingPayment;
use JoelButcher\Billing\Laravel\Projections\Models\BillingRefund;
use JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd\EndToEndTestCase;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Option\Some;
use Superscript\Monads\Result\Result;

final class RefundPaymentTest extends EndToEndTestCase
{
    public function test_a_refund_the_provider_reverses_pays_the_order_again(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '125.00');
        $refund = $this->refund($payment, '25.00')->unwrap();
        $this->card->refundSucceeded($refund);
        $this->settle();
        $refunded = $this->accounts();

        self::assertSame(WebhookOutcome::Processed, $this->card->refundReversed($refund, 'account_closed'));
        $this->settle();

        $row = BillingOrder::query()->findOrFail($order->toString());
        self::assertSame(
            [OrderState::Paid->value, 12_500, 12_500, 0],
            [$row->status, $row->amount_allocated, $row->amount_funded, $row->amount_refunded],
        );
        self::assertSame(RefundState::Reversed->value, $this->refundRow($refund)->state);
        self::assertSame(0, $this->accounts()['refunds'] ?? null);
        self::assertSame(2_500, abs($refunded['refunds'] ?? 0));

        // What came back can be refunded again.
        self::assertTrue($this->refund($payment, '125.00')->isOk());
    }

    public function test_a_taxed_refund_relieves_the_tax_and_records_it_on_the_line(): void
    {
        $payment = $this->payByCard($this->placeOrder(), '125.00');

        $refund = $this->refundTaxed($payment, '55.00', '5.00')->unwrap();
        $this->settle();
        $this->card->refundSucceeded($refund);
        $this->settle();

        $this->assertRecorded('billing.order.line_credited');
        self::assertSame(500, $this->accounts()['tax_liability:LEVY'] ?? null);
        self::assertSame(-5_000, $this->accounts()['refunds'] ?? null);
    }

    public function test_tax_beyond_what_the_line_has_left_is_refused_before_the_provider_is_asked(): void
    {
        $payment = $this->payByCard($this->placeOrder(), '125.00');
        $this->refundTaxed($payment, '88.00', '8.00')->unwrap();
        $this->settle();

        $refused = $this->refundTaxed($payment, '22.00', '3.00');

        self::assertTrue($refused->isErr());
        self::assertCount(1, $this->card->refunds()->refunds());
        self::assertSame(1, BillingRefund::query()->count());
    }

    public function test_a_refund_that_states_its_tax_must_name_the_line(): void
    {
        $payment = $this->payByCard($this->placeOrder(), '125.00');

        $refused = $this->resolve(RefundPayment::class)->refund($payment, Money::of('11.00', 'GBP'), RefundReason::CustomerRequest, new None, [new TaxTotal('LEVY', Money::of('1.00', 'GBP'))]);

        self::assertSame('A refund that states its tax must name the order line it reverses.', $refused->unwrapErr()->reason());
        self::assertSame(0, BillingRefund::query()->count());
    }

    public function test_a_line_is_refunded_and_the_order_becomes_partially_refunded(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '125.00');

        $refund = $this->refund($payment, '15.00', new Some(LineId::fromString('commission')))->unwrap();
        self::assertSame(RefundState::SubmittedToGateway->value, $this->refundRow($refund)->state);

        self::assertSame(WebhookOutcome::Processed, $this->card->refundSucceeded($refund));
        $this->settle();

        $this->assertRecorded('billing.refund.requested', function (object $event, string $stream) use ($refund, $payment): bool {
            if (! $event instanceof RefundRequested || $stream !== $refund->toString()) {
                return false;
            }

            return $event->charge->payment->equals($payment)
                && $event->charge->chargeReference->type === 'charge'
                && $event->charge->chargeTransaction->toString() === $this->chargeTransactionOf($payment)
                && $event->amount->isEqualTo(Money::of('15.00', 'GBP'))
                && $event->line->isSomeAnd(static fn (LineId $line): bool => $line->toString() === 'commission');
        });
        $this->assertRecorded('billing.refund.submitted_to_gateway', static fn (object $event, string $stream): bool => $stream === $refund->toString());
        $this->assertRecorded('billing.refund.succeeded', static fn (object $event, string $stream): bool => $event instanceof RefundSucceeded && $stream === $refund->toString());

        $orderRow = BillingOrder::query()->findOrFail($order->toString());
        self::assertSame(OrderState::PartiallyRefunded->value, $orderRow->status);
        self::assertSame(1500, $orderRow->amount_refunded);

        $row = $this->refundRow($refund);
        self::assertSame(RefundState::Succeeded->value, $row->state);
        self::assertSame('commission', $row->line_id);
        self::assertSame($order->toString(), $row->order_id);
        self::assertNotNull($row->settled_at);

        $sent = $this->card->refunds()->refunds();
        self::assertCount(1, $sent);
        self::assertSame('charge', $sent[0]->charge->type);
        self::assertSame(RefundReason::CustomerRequest, $sent[0]->reason);
        self::assertTrue($sent[0]->amount->isEqualTo(Money::of('15.00', 'GBP')));
        self::assertSame(
            $refund->toString(),
            $this->resolve(GatewayReferences::class)->referenceOf($refund, $this->card->provider(), 'refund', $this->tenant())->map(
                fn (ExternalRef $reference): string => $this->resolve(GatewayReferences::class)->find($reference)->unwrap()->stream,
            )->unwrap(),
        );
    }

    public function test_refunding_more_than_is_left_is_refused_before_the_provider_is_asked(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '125.00');

        $first = $this->refund($payment, '100.00')->unwrap();
        // A refund still waiting for the provider has spent its share already.
        $this->refund($payment, '5.00')->unwrap();
        $this->card->refundSucceeded($first);
        $this->settle();

        $refused = $this->refund($payment, '30.00');

        self::assertTrue($refused->isErr());
        self::assertSame('This payment has GBP 20.00 left to refund.', $refused->unwrapErr()->reason());
        self::assertTrue($refused->unwrapErr()->error()->isNone());
        self::assertCount(2, $this->card->refunds()->refunds());
        self::assertSame(2, BillingRefund::query()->count());

        // What is left can still be refunded.
        self::assertTrue($this->refund($payment, '20.00')->isOk());
    }

    public function test_a_refund_not_yet_relayed_is_counted_by_the_next(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '100.00');
        $refunds = $this->resolve(RefundPayment::class);

        $first = $refunds->refund($payment, Money::of('80.00', 'GBP'), RefundReason::CustomerRequest)->unwrap();

        // Nothing has been relayed yet, but the refund's row was written with it.
        self::assertSame(RefundState::Requested->value, $this->refundRow($first)->state);
        self::assertTrue(BillingRefund::refundedSoFar($this->tenant(), $payment)->isEqualTo(Money::of('80.00', 'GBP')));

        $refused = $refunds->refund($payment, Money::of('30.00', 'GBP'), RefundReason::CustomerRequest);

        self::assertTrue($refused->isErr());
        self::assertSame('This payment has GBP 20.00 left to refund.', $refused->unwrapErr()->reason());
        self::assertCount(1, $this->card->refunds()->refunds());

        // The relay finds the row already there and moves it on.
        $this->settle();
        self::assertSame(1, BillingRefund::query()->count());
        self::assertSame(RefundState::SubmittedToGateway->value, $this->refundRow($first)->state);
        self::assertSame(8000, $this->refundRow($first)->amount);
    }

    public function test_a_refund_the_provider_refuses_at_once_frees_its_amount_before_the_relay(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '100.00');
        $refunds = $this->resolve(RefundPayment::class);
        $this->card->refuseNextRefund(new GatewayError($this->card->provider(), 'refund_declined', 'The refund could not be made.', false, new None));

        $refused = $refunds->refund($payment, Money::of('100.00', 'GBP'), RefundReason::CustomerRequest);

        self::assertTrue($refused->isErr());
        self::assertSame(RefundState::Failed->value, BillingRefund::query()->sole()->state);
        self::assertTrue($refunds->refund($payment, Money::of('100.00', 'GBP'), RefundReason::CustomerRequest)->isOk());
    }

    public function test_a_refund_the_provider_rejects_later_is_failed(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '125.00');

        $refund = $this->refund($payment, '125.00')->unwrap();
        self::assertSame(WebhookOutcome::Processed, $this->card->refundFailed($refund, 'charge_too_old'));
        $this->settle();

        $this->assertRecorded('billing.refund.failed', static fn (object $event, string $stream): bool => $event instanceof RefundFailed
            && $stream === $refund->toString()
            && $event->error->code === 'charge_too_old');
        $this->assertNotRecorded('billing.refund.succeeded');

        $row = $this->refundRow($refund);
        self::assertSame(RefundState::Failed->value, $row->state);
        self::assertSame('charge_too_old', $row->failure_reason);
        self::assertSame(OrderState::Paid->value, BillingOrder::query()->findOrFail($order->toString())->status);

        // A failed refund spends nothing, so the whole payment can be refunded again.
        self::assertTrue($this->refund($payment, '125.00')->isOk());
    }

    public function test_a_full_refund_marks_the_order_refunded(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '125.00');

        $refund = $this->refund($payment, '125.00')->unwrap();
        $this->card->refundSucceeded($refund);
        $this->settle();

        $orderRow = BillingOrder::query()->findOrFail($order->toString());
        self::assertSame(OrderState::Refunded->value, $orderRow->status);
        self::assertSame(12500, $orderRow->amount_refunded);
        self::assertTrue(BillingRefund::refundedSoFar($this->tenant(), $payment)->isEqualTo(Money::of('125.00', 'GBP')));
    }

    public function test_a_refund_the_provider_refuses_at_once_is_failed_and_refused(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '125.00');
        $error = new GatewayError($this->card->provider(), 'refund_declined', 'The refund could not be made.', false, new None);
        $this->card->refuseNextRefund($error);

        $result = $this->refund($payment, '40.00');

        self::assertTrue($result->isErr());
        self::assertSame('The refund could not be made.', $result->unwrapErr()->reason());
        self::assertSame($error, $result->unwrapErr()->error()->unwrap());
        $this->assertRecorded('billing.refund.failed', static fn (object $event): bool => $event instanceof RefundFailed && $event->error->code === 'refund_declined');
        $this->assertNotRecorded('billing.refund.submitted_to_gateway');
        self::assertSame(RefundState::Failed->value, BillingRefund::query()->sole()->state);

        // The refusal was for that refund only.
        self::assertTrue($this->refund($payment, '125.00')->isOk());
    }

    public function test_a_captured_authorization_is_refunded_against_the_reference_it_was_captured_under(): void
    {
        $order = $this->placeOrder();
        $amount = Money::of('125.00', 'GBP');
        $checkout = $this->resolve(AuthorizeCard::class);
        $payment = $checkout->authorize($order, $amount, $this->card->provider(), new ExternalRef($this->card->provider(), 'card', 'tok_visa'), AuthorizationTerms::singleCapture($amount))->unwrap();
        $this->settle();
        $checkout->capture($payment, $amount)->unwrap();
        $this->settle();
        $this->card->captured($payment, $amount);
        $this->settle();

        $refund = $this->refund($payment, '25.00')->unwrap();
        $this->card->refundSucceeded($refund);
        $this->settle();

        self::assertSame('authorization', $this->card->refunds()->refunds()[0]->charge->type);
        self::assertSame(OrderState::PartiallyRefunded->value, BillingOrder::query()->findOrFail($order->toString())->status);
    }

    public function test_a_payment_with_nothing_captured_is_refused(): void
    {
        $order = $this->placeOrder();
        $uncaptured = $this->chargeCard($order, '125.00')->unwrap();

        foreach ([$uncaptured, PaymentId::fromString('pay-missing')] as $payment) {
            $result = $this->refund($payment, '10.00');

            self::assertTrue($result->isErr());
            self::assertSame("The payment {$payment->toString()} has nothing captured to refund.", $result->unwrapErr()->reason());
        }

        self::assertSame([], $this->card->refunds()->refunds());
        $this->assertNotRecorded('billing.refund.requested');
    }

    public function test_a_captured_payment_the_read_models_have_not_caught_up_with_is_refused_for_now(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '125.00');
        // As though the relay had not yet delivered the payment's events.
        $row = BillingPayment::query()->findOrFail($payment->toString());
        BillingPayment::query()->whereKey($payment->toString())->delete();

        $result = $this->refund($payment, '10.00');

        self::assertTrue($result->isErr());
        self::assertSame("The payment {$payment->toString()} is still being recorded. Please try again in a moment.", $result->unwrapErr()->reason());
        self::assertTrue($result->unwrapErr()->error()->isNone());
        self::assertSame([], $this->card->refunds()->refunds());
        $this->assertNotRecorded('billing.refund.requested');

        BillingPayment::query()->insert($row->getAttributes());
        self::assertTrue($this->refund($payment, '10.00')->isOk());
    }

    /**
     * Refunds the amount of the payment for a customer's request, and settles.
     *
     * @param  Option<LineId>  $line
     * @return Result<RefundId, CheckoutRefused>
     */
    private function refund(PaymentId $payment, string $amount, Option $line = new None): Result
    {
        $result = $this->resolve(RefundPayment::class)->refund($payment, Money::of($amount, 'GBP'), RefundReason::CustomerRequest, $line);
        $this->settle();

        return $result;
    }

    private function refundRow(RefundId $refund): BillingRefund
    {
        return BillingRefund::query()->findOrFail($refund->toString());
    }

    /**
     * The ledger transaction id the payment's capture was posted under.
     */
    private function chargeTransactionOf(PaymentId $payment): string
    {
        $id = null;

        $this->assertRecorded('billing.payment.captured', static function (object $event, string $stream, Message $message) use ($payment, &$id): bool {
            if ($event instanceof PaymentCaptured && $stream === $payment->toString()) {
                $id = 'txn-'.Messages::eventId($message);

                return true;
            }

            return false;
        });

        self::assertIsString($id);

        return $id;
    }

    private function tenant(): TenantId
    {
        return TenantId::single();
    }

    /**
     * @return Result<RefundId, CheckoutRefused>
     */
    private function refundTaxed(PaymentId $payment, string $amount, string $tax): Result
    {
        return $this->resolve(RefundPayment::class)->refund(
            $payment,
            Money::of($amount, 'GBP'),
            RefundReason::CustomerRequest,
            new Some(LineId::fromString('plan')),
            [new TaxTotal('LEVY', Money::of($tax, 'GBP'))],
        );
    }

    /**
     * Each account's credits less its debits, in minor units.
     *
     * @return array<string, int>
     */
    private function accounts(): array
    {
        $balances = [];

        foreach (BillingLedgerLine::query()->get() as $line) {
            $balances[$line->account] = ($balances[$line->account] ?? 0) + ($line->side === 'credit' ? $line->amount : -$line->amount);
        }

        return $balances;
    }
}
