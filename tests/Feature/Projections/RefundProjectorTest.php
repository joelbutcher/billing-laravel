<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Billing\Laravel\Exceptions\UnprojectedPayment;
use JoelButcher\Billing\Laravel\Projections\Models\BillingRefund;
use JoelButcher\Billing\Laravel\Projections\Projectors\RefundProjector;
use JoelButcher\Billing\Laravel\Projections\Values;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;

final class RefundProjectorTest extends ProjectionTestCase
{
    use RecordsRefunds;

    public function test_a_refund_moves_from_requested_through_submitted_to_succeeded(): void
    {
        $payment = $this->capturedPayment('pay-1');
        $refund = RefundId::fromString('refund-1');

        $this->request($refund, $payment, '30.00', new Some(LineId::fromString('line-2')));
        $this->project($payment, $refund);

        $row = BillingRefund::query()->findOrFail('refund-1');
        self::assertSame(RefundState::Requested->value, $row->state);
        self::assertSame('pay-1', $row->payment_id);
        self::assertSame('ord-1', $row->order_id);
        self::assertSame('line-2', $row->line_id);
        self::assertSame(3_000, $row->amount);
        self::assertSame('GBP', $row->currency);
        self::assertTrue(Money::of('30.00', 'GBP')->isEqualTo($row->amountMoney()));
        self::assertSame(RefundDestination::Gateway->value, $row->route);
        self::assertSame(
            Values::timestamp(Instants::fromNative($this->stream($refund)[0]->timeOfRecording())),
            $row->requested_at->format('Y-m-d H:i:s.u'),
        );
        self::assertNull($row->settled_at);
        self::assertNull($row->failure_reason);

        $this->continue($refund, static fn (Refund $r) => $r->submitToGateway(self::ack('re_1', 10)));
        $this->project($refund);
        self::assertSame(RefundState::SubmittedToGateway->value, BillingRefund::query()->findOrFail('refund-1')->state);

        $this->continue($refund, static fn (Refund $r) => $r->succeed(TransactionId::fromString('refund-txn-1'), Instant::of(1_800_000_020)));
        $this->project($refund);

        $row = BillingRefund::query()->findOrFail('refund-1');
        self::assertSame(RefundState::Succeeded->value, $row->state);
        self::assertSame(Values::timestamp(Instant::of(1_800_000_020)), $row->settled_at?->format('Y-m-d H:i:s.u'));
        self::assertNull($row->failure_reason);
    }

    public function test_a_requested_refund_delivered_after_its_row_moved_on_is_left_as_it_is(): void
    {
        $payment = $this->capturedPayment('pay-1');
        $refund = RefundId::fromString('refund-1');
        $this->request($refund, $payment, '30.00');
        $this->continue($refund, static fn (Refund $r) => $r->submitToGateway(self::ack('re_1', 10)));
        $this->project($payment, $refund);

        $this->resolve(RefundProjector::class)->project($this->stream($refund)[0]);

        $row = BillingRefund::query()->sole();
        self::assertSame(RefundState::SubmittedToGateway->value, $row->state);
        self::assertSame(3_000, $row->amount);
    }

    public function test_a_refund_for_a_payment_not_yet_projected_has_no_order(): void
    {
        $refund = RefundId::fromString('refund-1');

        $this->request($refund, PaymentId::fromString('pay-unknown'), '10.00');
        $this->project($refund);

        $row = BillingRefund::query()->findOrFail('refund-1');
        self::assertNull($row->order_id);
        self::assertNull($row->line_id);
    }

    public function test_a_failed_refund_keeps_the_provider_s_reason_and_never_settles(): void
    {
        $payment = $this->capturedPayment('pay-1');
        $refund = RefundId::fromString('refund-1');

        $this->request($refund, $payment, '30.00');
        $this->continue($refund, static function (Refund $r): void {
            $r->submitToGateway(self::ack('re_1', 10));
            $r->fail(
                new GatewayError(Provider::fromString('acme'), 'refund_failed', 'The card account is closed.', false, new None),
                Instant::of(1_800_000_020),
            );
        });
        $this->project($payment, $refund);

        $row = BillingRefund::query()->findOrFail('refund-1');
        self::assertSame(RefundState::Failed->value, $row->state);
        self::assertSame('The card account is closed.', $row->failure_reason);
        self::assertNull($row->settled_at);
    }

    public function test_refunded_so_far_sums_every_refund_of_the_payment_that_has_not_failed(): void
    {
        $payment = $this->capturedPayment('pay-1');
        $other = $this->capturedPayment('pay-2');
        $requested = RefundId::fromString('refund-1');
        $settled = RefundId::fromString('refund-2');
        $failed = RefundId::fromString('refund-3');
        $elsewhere = RefundId::fromString('refund-4');

        $this->request($requested, $payment, '10.00');
        $this->request($settled, $payment, '25.00');
        $this->continue($settled, static function (Refund $r): void {
            $r->submitToGateway(self::ack('re_2', 10));
            $r->succeed(TransactionId::fromString('refund-txn-2'), Instant::of(1_800_000_020));
        });
        $this->request($failed, $payment, '40.00');
        $this->continue($failed, static fn (Refund $r) => $r->fail(
            new GatewayError(Provider::fromString('acme'), 'refund_failed', 'Declined.', false, new None),
            Instant::of(1_800_000_030),
        ));
        $this->request($elsewhere, $other, '5.00');
        $this->project($payment, $other, $requested, $settled, $failed, $elsewhere);

        $sum = BillingRefund::refundedSoFar(TenantId::single(), $payment);

        self::assertTrue(Money::of('35.00', 'GBP')->isEqualTo($sum), "Expected GBP 35.00, got {$sum}.");
    }

    public function test_refunded_so_far_counts_only_refunds_in_the_payment_s_currency(): void
    {
        $payment = $this->capturedPayment('pay-1');
        $this->request(RefundId::fromString('refund-1'), $payment, '10.00');
        $this->project($payment, RefundId::fromString('refund-1'));
        BillingRefund::query()->insert([
            'refund_id' => 'refund-2',
            'payment_id' => 'pay-1',
            'currency' => 'EUR',
            'amount' => 5_000,
            'route' => RefundDestination::Gateway->value,
            'state' => RefundState::Requested->value,
            'requested_at' => Values::timestamp(Instant::of(1_800_000_000)),
            'tenant_id' => TenantId::single()->toString(),
        ]);

        $sum = BillingRefund::refundedSoFar(TenantId::single(), $payment);

        self::assertTrue(Money::of('10.00', 'GBP')->isEqualTo($sum), "Expected GBP 10.00, got {$sum}.");
    }

    public function test_refunded_so_far_is_zero_in_the_payment_s_currency_before_any_refund(): void
    {
        $payment = $this->capturedPayment('pay-1');
        $this->project($payment);

        $sum = BillingRefund::refundedSoFar(TenantId::single(), $payment);

        self::assertTrue(Money::zero('GBP')->isEqualTo($sum));
    }

    public function test_refunded_so_far_refuses_a_payment_the_read_model_does_not_know(): void
    {
        $this->expectException(UnprojectedPayment::class);
        $this->expectExceptionMessage('pay-unknown');

        BillingRefund::refundedSoFar(TenantId::single(), PaymentId::fromString('pay-unknown'));
    }
}
