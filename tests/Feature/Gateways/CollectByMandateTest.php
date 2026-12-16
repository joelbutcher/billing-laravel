<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Brick\DateTime\LocalDate;
use Brick\Money\Money;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\RevokeMandate;
use JoelButcher\Billing\Core\Payments\Event\MandateReferenceAttached;
use JoelButcher\Billing\Core\Payments\Event\PaymentSubmitted;
use JoelButcher\Billing\Core\Process\Notification\DirectDebitConfirmationOverdue;
use JoelButcher\Billing\Core\Process\Notification\FallbackPaymentMethodRequested;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Exceptions\MismatchedMandateProvider;
use JoelButcher\Billing\Laravel\Gateways\Checkout\CheckoutRefused;
use JoelButcher\Billing\Laravel\Gateways\Checkout\CollectByMandate;
use JoelButcher\Billing\Laravel\Gateways\Checkout\RefundPayment;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Projections\Models\BillingPayment;
use JoelButcher\Billing\Laravel\Projections\Models\BillingRefund;
use JoelButcher\Billing\Laravel\Testing\FakeMandateProvider;
use JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd\EndToEndTestCase;
use Superscript\Monads\Option\Some;
use Superscript\Monads\Result\Result;

final class CollectByMandateTest extends EndToEndTestCase
{
    private FakeMandateProvider $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bank = FakeMandateProvider::register($this->application());
    }

    public function test_a_confirmed_collection_pays_the_order(): void
    {
        $order = $this->placeOrder();
        $mandate = $this->bank->setUpMandate('cus-1');

        $payment = $this->collect($order, $mandate)->unwrap();

        $this->assertRecorded('billing.payment.mandate_reference_attached', static fn (object $event, string $stream): bool => $event instanceof MandateReferenceAttached
            && $stream === $payment->toString()
            && $event->mandate->ref->equals($mandate));
        $this->assertRecorded('billing.payment.submitted', static fn (object $event, string $stream): bool => $event instanceof PaymentSubmitted
            && $stream === $payment->toString()
            && $event->reference->type === 'collection');

        $row = $this->paymentRow($payment);
        self::assertSame(MethodFamily::Mandate->value, $row->family);
        self::assertSame(PaymentState::Submitted->value, $row->status);
        self::assertSame($mandate->id, $row->mandate_reference);
        self::assertStringStartsWith('mandate_', $mandate->id);

        $request = $this->bank->gateway()->collections()[0];
        self::assertTrue($request->mandate->equals($mandate));
        self::assertSame('collect:'.$payment->toString(), $request->idempotencyKey->toString());
        self::assertTrue($request->amount->isEqualTo(Money::of('125.00', 'GBP')));
        self::assertTrue($request->chargeDate->isNone());

        self::assertSame(WebhookOutcome::Processed, $this->bank->confirm($payment));
        $this->settle();

        self::assertSame(PaymentState::Confirmed->value, $this->paymentRow($payment)->status);
        $orderRow = BillingOrder::query()->findOrFail($order->toString());
        self::assertSame(OrderState::Paid->value, $orderRow->status);
        self::assertSame(12500, $orderRow->amount_allocated);
        $this->assertNoOpenSagas();
    }

    public function test_a_confirmed_collection_is_refunded_against_the_collection(): void
    {
        $bank = RefundingMandateProvider::register($this->application());
        $order = $this->placeOrder();
        $payment = $this->resolve(CollectByMandate::class)->collect(
            $order,
            Money::of('125.00', 'GBP'),
            $bank->provider(),
            $bank->setUpMandate('cus-1'),
        )->unwrap();
        $this->settle();
        self::assertSame(WebhookOutcome::Processed, $bank->confirm($payment));
        $this->settle();

        $refund = $this->resolve(RefundPayment::class)->refund($payment, Money::of('25.00', 'GBP'), RefundReason::CustomerRequest)->unwrap();
        $this->settle();

        $sent = $bank->refunds()->refunds();
        self::assertCount(1, $sent);
        self::assertSame('collection', $sent[0]->charge->type);
        self::assertTrue($sent[0]->amount->isEqualTo(Money::of('25.00', 'GBP')));
        $this->assertRecorded('billing.refund.submitted_to_gateway', static fn (object $event, string $stream): bool => $stream === $refund->toString());
        self::assertSame(RefundState::SubmittedToGateway->value, BillingRefund::query()->findOrFail($refund->toString())->state);

        $refused = $this->resolve(RefundPayment::class)->refund($payment, Money::of('101.00', 'GBP'), RefundReason::CustomerRequest);
        self::assertSame('This payment has GBP 100.00 left to refund.', $refused->unwrapErr()->reason());
    }

    public function test_the_requested_charge_date_reaches_the_provider(): void
    {
        $order = $this->placeOrder();

        $this->collect($order, $this->bank->setUpMandate('cus-1'), LocalDate::of(2026, 11, 2))->unwrap();

        self::assertTrue($this->bank->gateway()->collections()[0]->chargeDate->isSomeAnd(
            static fn (LocalDate $date): bool => $date->isEqualTo(LocalDate::of(2026, 11, 2)),
        ));
    }

    public function test_a_failed_collection_asks_for_another_way_to_pay(): void
    {
        Event::fake([FallbackPaymentMethodRequested::class]);
        $order = $this->placeOrder();
        $payment = $this->collect($order, $this->bank->setUpMandate('cus-1'))->unwrap();

        self::assertSame(WebhookOutcome::Processed, $this->bank->fail($payment, 'refer_to_payer'));
        $this->settle();

        $this->assertRecorded('billing.payment.failed', static fn (object $event, string $stream): bool => $stream === $payment->toString());
        $row = $this->paymentRow($payment);
        self::assertSame(PaymentState::Failed->value, $row->status);
        self::assertSame('refer_to_payer', $row->failure_reason);
        Event::assertDispatched(FallbackPaymentMethodRequested::class, static fn (FallbackPaymentMethodRequested $fallback): bool => $fallback->order->equals($order)
            && (string) $fallback->amountDue->getAmount() === '125.00');
        $this->assertEffectApplied(FallbackPaymentMethodRequested::class);
        self::assertNotSame(OrderState::Paid->value, BillingOrder::query()->findOrFail($order->toString())->status);
    }

    public function test_an_indemnity_claim_reverses_the_allocation_until_the_dispute_is_won(): void
    {
        $order = $this->placeOrder();
        $payment = $this->collect($order, $this->bank->setUpMandate('cus-1'))->unwrap();
        $this->bank->confirm($payment);
        $this->settle();
        self::assertSame(OrderState::Paid->value, BillingOrder::query()->findOrFail($order->toString())->status);

        self::assertSame(WebhookOutcome::Processed, $this->bank->indemnityClaim($payment));
        $this->settle();

        $this->assertRecorded('billing.payment.disputed', static fn (object $event, string $stream): bool => $stream === $payment->toString());
        self::assertSame(PaymentState::Disputed->value, $this->paymentRow($payment)->status);
        $disputed = BillingOrder::query()->findOrFail($order->toString());
        self::assertNotSame(OrderState::Paid->value, $disputed->status);
        self::assertSame(0, $disputed->amount_allocated);

        self::assertSame(WebhookOutcome::Processed, $this->bank->resolveDispute($payment, won: true));
        $this->settle();

        self::assertSame(PaymentState::Confirmed->value, $this->paymentRow($payment)->status);
        $won = BillingOrder::query()->findOrFail($order->toString());
        self::assertSame(OrderState::Paid->value, $won->status);
        self::assertSame(12500, $won->amount_allocated);
    }

    public function test_a_lost_indemnity_claim_leaves_the_order_unpaid(): void
    {
        $order = $this->placeOrder();
        $payment = $this->collect($order, $this->bank->setUpMandate('cus-1'))->unwrap();
        $this->bank->confirm($payment);
        $this->settle();
        $this->bank->indemnityClaim($payment);
        $this->settle();

        self::assertSame(WebhookOutcome::Processed, $this->bank->resolveDispute($payment, won: false));
        $this->settle();

        self::assertSame(PaymentState::DisputeLost->value, $this->paymentRow($payment)->status);
        self::assertSame(0, BillingOrder::query()->findOrFail($order->toString())->amount_allocated);
    }

    public function test_a_collection_refused_at_submission_is_a_value_and_fails_the_payment(): void
    {
        Event::fake([FallbackPaymentMethodRequested::class]);
        $order = $this->placeOrder();
        $error = new GatewayError($this->bank->provider(), 'mandate_cancelled', 'Your Direct Debit has been cancelled by your bank.', false, new Some('mandate_cancelled'));
        $this->bank->refuseNext($error);

        $result = $this->collect($order, $this->bank->setUpMandate('cus-1'));

        self::assertTrue($result->isErr());
        $refusal = $result->unwrapErr();
        self::assertSame('Your Direct Debit has been cancelled by your bank.', $refusal->reason());
        self::assertSame($error, $refusal->error()->unwrap());

        $this->assertRecorded('billing.payment.failed');
        $this->assertNotRecorded('billing.payment.submitted');
        self::assertSame(0, DB::table(GatewayReferences::TABLE)->where('kind', 'collection')->count());

        $row = BillingPayment::query()->findOrFail($this->onlyPaymentId());
        self::assertSame(PaymentState::Failed->value, $row->status);
        Event::assertDispatched(FallbackPaymentMethodRequested::class, static fn (FallbackPaymentMethodRequested $fallback): bool => $fallback->order->equals($order));
        $this->assertEffectApplied(FallbackPaymentMethodRequested::class);

        // The refusal was for that collection only.
        self::assertTrue($this->collect($order, $this->bank->setUpMandate('cus-1'))->isOk());
    }

    public function test_a_late_confirmation_still_lands_after_the_window_passes(): void
    {
        Event::fake([DirectDebitConfirmationOverdue::class]);
        $order = $this->placeOrder();
        $payment = $this->collect($order, $this->bank->setUpMandate('cus-1'))->unwrap();

        $this->travel(6)->days();
        self::assertSame(0, Artisan::call('billing:fire-deadlines'));
        $this->settle();

        Event::assertDispatched(DirectDebitConfirmationOverdue::class, static fn (DirectDebitConfirmationOverdue $overdue): bool => $overdue->payment->equals($payment)
            && $overdue->order->equals($order));
        $this->assertEffectApplied(DirectDebitConfirmationOverdue::class);

        self::assertSame(WebhookOutcome::Processed, $this->bank->confirm($payment));
        $this->settle();

        self::assertSame(OrderState::Paid->value, BillingOrder::query()->findOrFail($order->toString())->status);
    }

    public function test_a_revoked_mandate_is_cleared_from_the_payment(): void
    {
        $order = $this->placeOrder();
        $payment = $this->collect($order, $this->bank->setUpMandate('cus-1'))->unwrap();

        $bus = $this->resolve(CommandBus::class);
        $this->inBillingContext(static fn () => $bus->dispatch(AddressedCommand::of($payment, new RevokeMandate)));
        $this->settle();

        self::assertNull($this->paymentRow($payment)->mandate_reference);
    }

    public function test_a_mandate_of_another_provider_is_a_programmer_error_and_records_nothing(): void
    {
        $order = $this->placeOrder();
        $foreign = new ExternalRef(Provider::fromString('other_bank'), 'mandate', 'mandate_foreign');

        try {
            $this->collect($order, $foreign);
            self::fail('Collecting under another provider\'s mandate should throw.');
        } catch (MismatchedMandateProvider $mismatch) {
            self::assertStringContainsString('other_bank', $mismatch->getMessage());
        }

        $this->assertNotRecorded('billing.payment.initiated');
        self::assertSame([], $this->bank->gateway()->collections());
    }

    public function test_an_order_the_adapter_has_never_seen_is_refused_without_collecting(): void
    {
        $result = $this->collect(OrderId::fromString('ord-missing'), $this->bank->setUpMandate('cus-1'));

        self::assertTrue($result->isErr());
        self::assertSame([], $this->bank->gateway()->collections());
        $this->assertNotRecorded('billing.payment.initiated');
    }

    /**
     * Collects £125.00 under the mandate and settles.
     *
     * @return Result<PaymentId, CheckoutRefused>
     */
    private function collect(OrderId $order, ExternalRef $mandate, ?LocalDate $chargeDate = null): Result
    {
        $result = $this->resolve(CollectByMandate::class)->collect(
            $order,
            Money::of('125.00', 'GBP'),
            $this->bank->provider(),
            $mandate,
            $chargeDate,
        );

        $this->settle();

        return $result;
    }

    private function paymentRow(PaymentId $payment): BillingPayment
    {
        return BillingPayment::query()->findOrFail($payment->toString());
    }

    private function onlyPaymentId(): string
    {
        $id = BillingPayment::query()->orderBy('payment_id')->value('payment_id');
        self::assertIsString($id);

        return $id;
    }
}
