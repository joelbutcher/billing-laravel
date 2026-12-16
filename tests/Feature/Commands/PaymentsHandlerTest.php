<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Commands;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\AttachMandateReference;
use JoelButcher\Billing\Core\Payments\Command\AuthorizePayment;
use JoelButcher\Billing\Core\Payments\Command\CapturePayment;
use JoelButcher\Billing\Core\Payments\Command\ChargeDisputeFee;
use JoelButcher\Billing\Core\Payments\Command\ConfirmCollection;
use JoelButcher\Billing\Core\Payments\Command\DisputePayment;
use JoelButcher\Billing\Core\Payments\Command\ExpireAuthorization;
use JoelButcher\Billing\Core\Payments\Command\FailPayment;
use JoelButcher\Billing\Core\Payments\Command\IncrementAuthorization;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Payments\Command\RecordNetworkTransaction;
use JoelButcher\Billing\Core\Payments\Command\RequestCapture;
use JoelButcher\Billing\Core\Payments\Command\RequireAction;
use JoelButcher\Billing\Core\Payments\Command\ResolveDispute;
use JoelButcher\Billing\Core\Payments\Command\ReverseAuthorization;
use JoelButcher\Billing\Core\Payments\Command\RevokeMandate;
use JoelButcher\Billing\Core\Payments\Command\SubmitCollection;
use JoelButcher\Billing\Core\Payments\Command\VoidAuthorization;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;

final class PaymentsHandlerTest extends CommandTestCase
{
    public function test_an_instant_charge_that_needs_the_payer_then_captures(): void
    {
        $payment = $this->initiate('pay-1', MethodFamily::Instant, '100.00');

        $this->dispatch(
            $payment,
            new RequireAction(self::ref('acme', 'redirect', '3ds_1')),
            new CapturePayment(self::gbp('100.00'), self::ref('acme', 'charge', 'ch_1'), 'evt-1', self::at(1)),
            new RecordNetworkTransaction(self::ref('acme', 'network_transaction', 'ntx_1')),
        );

        self::assertSame(
            ['billing.payment.initiated', 'billing.payment.action_required', 'billing.payment.captured', 'billing.payment.network_transaction_recorded'],
            $this->recordedEvents(),
        );
    }

    public function test_a_failed_payment_records_failed(): void
    {
        $payment = $this->initiate('pay-1', MethodFamily::Instant, '100.00');

        $this->dispatch($payment, new FailPayment(
            new GatewayError(Provider::fromString('acme'), 'card_declined', 'Card declined', false, new None),
            'evt-1',
        ));

        self::assertSame(['billing.payment.initiated', 'billing.payment.failed'], $this->recordedEvents());
    }

    public function test_an_authorization_is_adjusted_and_captured(): void
    {
        $payment = $this->initiate('pay-1', MethodFamily::AuthCapture, '150.00');
        $authorization = self::ref('acme', 'authorization', 'auth_1');

        $this->dispatch(
            $payment,
            new AuthorizePayment(self::gbp('100.00'), AuthorizationTerms::survivingPartialCapture(self::gbp('100.00')), $authorization),
            new IncrementAuthorization(self::gbp('20.00'), $authorization),
            new ReverseAuthorization(self::gbp('10.00'), $authorization),
            new RequestCapture(self::gbp('60.00')),
            new CapturePayment(self::gbp('60.00'), self::ref('acme', 'charge', 'ch_1'), 'evt-1', self::at(1)),
        );

        self::assertSame([
            'billing.payment.initiated',
            'billing.payment.authorized',
            'billing.payment.authorization_incremented',
            'billing.payment.authorization_reversed',
            'billing.payment.capture_requested',
            'billing.payment.captured',
        ], $this->recordedEvents());
    }

    public function test_an_authorization_is_voided_or_expires(): void
    {
        $voided = $this->authorized('pay-1');
        $expired = $this->authorized('pay-2');

        $this->dispatch($voided, new VoidAuthorization(self::ref('acme', 'authorization', 'auth_1')));
        $this->dispatch($expired, new ExpireAuthorization(self::at(7 * 86_400)));

        self::assertSame(['billing.payment.initiated', 'billing.payment.authorized', 'billing.payment.voided'], $this->recordedEvents('pay-1'));
        self::assertSame(['billing.payment.initiated', 'billing.payment.authorized', 'billing.payment.authorization_expired'], $this->recordedEvents('pay-2'));
    }

    public function test_a_dispute_is_opened_charged_and_resolved(): void
    {
        $payment = $this->initiate('pay-1', MethodFamily::Instant, '100.00');
        $charge = self::ref('acme', 'charge', 'ch_1');

        $this->dispatch(
            $payment,
            new CapturePayment(self::gbp('100.00'), $charge, 'evt-1', self::at(1)),
            new DisputePayment(self::gbp('100.00'), $charge, 'evt-2', self::at(2)),
            new ChargeDisputeFee(self::gbp('15.00'), self::ref('acme', 'dispute_fee', 'fee_1'), 'evt-3', self::at(3)),
            new ResolveDispute(DisputeOutcome::Won, 'evt-4'),
        );

        self::assertSame([
            'billing.payment.initiated',
            'billing.payment.captured',
            'billing.payment.disputed',
            'billing.payment.dispute_fee_charged',
            'billing.payment.dispute_resolved',
        ], $this->recordedEvents());
    }

    public function test_a_direct_debit_is_mandated_submitted_and_confirmed(): void
    {
        $payment = $this->initiate('pay-1', MethodFamily::Mandate, '100.00', 'debits');
        $collection = self::ref('debits', 'collection', 'co_1');

        $this->dispatch(
            $payment,
            new AttachMandateReference(new MandateReference(self::ref('debits', 'mandate', 'md_1'))),
            new SubmitCollection($collection),
            new ConfirmCollection(self::gbp('100.00'), $collection, 'evt-1', self::at(3 * 86_400)),
            new RevokeMandate,
        );

        self::assertSame([
            'billing.payment.initiated',
            'billing.payment.mandate_reference_attached',
            'billing.payment.submitted',
            'billing.payment.confirmed',
            'billing.payment.mandate_revoked',
        ], $this->recordedEvents());
    }

    private function initiate(string $id, MethodFamily $family, string $amount, string $provider = 'acme'): PaymentId
    {
        $payment = PaymentId::fromString($id);

        $this->dispatch($payment, new InitiatePayment(
            $payment,
            $family,
            self::gbp($amount),
            Provider::fromString($provider),
            new Some(OrderId::fromString('ord-1')),
            new None,
        ));

        return $payment;
    }

    private function authorized(string $id): PaymentId
    {
        $payment = $this->initiate($id, MethodFamily::AuthCapture, '100.00');

        $this->dispatch($payment, new AuthorizePayment(
            self::gbp('100.00'),
            AuthorizationTerms::singleCapture(self::gbp('100.00')),
            self::ref('acme', 'authorization', 'auth_1'),
        ));

        return $payment;
    }
}
