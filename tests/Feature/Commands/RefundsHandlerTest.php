<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Commands;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRejectionReason;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Refunds\Command\FailRefund;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Core\Refunds\Command\ReverseRefund;
use JoelButcher\Billing\Core\Refunds\Command\SubmitRefund;
use JoelButcher\Billing\Core\Refunds\Command\SucceedRefund;
use JoelButcher\Billing\Core\Refunds\Command\SucceedRefundFromGateway;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Superscript\Monads\Option\None;

final class RefundsHandlerTest extends CommandTestCase
{
    public function test_requesting_a_refund_records_requested(): void
    {
        $refund = RefundId::fromString('refund-1');

        $this->dispatch($refund, self::request($refund, '40.00'));

        self::assertSame(['billing.refund.requested'], $this->recordedEvents());
    }

    public function test_a_refused_refund_request_is_logged_not_thrown(): void
    {
        $logger = new RecordingLogger;
        $this->application()->instance(LoggerInterface::class, $logger);
        $refund = RefundId::fromString('refund-1');

        $this->dispatch($refund, self::request($refund, '140.00'));

        self::assertSame(0, DB::table('billing_events')->count());
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
        self::assertSame(RefundRejectionReason::ExceedsRefundable->value, $logger->records[0]['context']['reason']);
        self::assertSame('refund-1', $logger->records[0]['context']['refund_id']);
    }

    public function test_a_refund_is_submitted_succeeded_and_failed_through_its_commands(): void
    {
        $settled = RefundId::fromString('refund-1');
        $failed = RefundId::fromString('refund-2');

        $this->dispatch(
            $settled,
            self::request($settled, '40.00'),
            new SubmitRefund($settled, new GatewayAck(self::ref('acme', 'refund', 're_1'), self::at(1))),
            new SucceedRefund($settled, TransactionId::fromString('refund-txn-1'), self::at(2)),
        );
        $this->dispatch(
            $failed,
            self::request($failed, '20.00'),
            new SubmitRefund($failed, new GatewayAck(self::ref('acme', 'refund', 're_2'), self::at(3))),
            new FailRefund($failed, new GatewayError(Provider::fromString('acme'), 'refund_failed', 'The card account is closed.', false, new None), self::at(4)),
        );

        self::assertSame(['billing.refund.requested', 'billing.refund.submitted_to_gateway', 'billing.refund.succeeded'], $this->recordedEvents('refund-1'));
        self::assertSame(['billing.refund.requested', 'billing.refund.submitted_to_gateway', 'billing.refund.failed'], $this->recordedEvents('refund-2'));
    }

    public function test_a_success_the_provider_reports_first_records_the_submission_and_can_be_reversed(): void
    {
        $refund = RefundId::fromString('refund-1');

        $this->dispatch(
            $refund,
            self::request($refund, '40.00'),
            new SucceedRefundFromGateway($refund, self::ref('acme', 'refund', 're_1'), TransactionId::fromString('refund-txn-1'), self::at(1)),
            new ReverseRefund($refund, new GatewayError(Provider::fromString('acme'), 'account_closed', 'The card account is closed.', false, new None), TransactionId::fromString('refund-txn-2'), self::at(2)),
        );

        self::assertSame([
            'billing.refund.requested',
            'billing.refund.submitted_to_gateway',
            'billing.refund.succeeded',
            'billing.refund.reversed',
        ], $this->recordedEvents());
    }

    private static function request(RefundId $refund, string $amount): RequestRefund
    {
        return new RequestRefund(
            $refund,
            RefundedCharge::of(PaymentId::fromString('pay-1'), TransactionId::fromString('txn-1'), self::ref('acme', 'charge', 'ch_1')),
            self::gbp($amount),
            RefundReason::CustomerRequest,
            new ChargeRefundability(self::gbp('100.00'), self::gbp('0.00')),
            RefundRoute::toGateway(),
        );
    }
}
