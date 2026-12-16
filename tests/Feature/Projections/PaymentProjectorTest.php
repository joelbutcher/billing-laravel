<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Laravel\Projections\Models\BillingPayment;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;

final class PaymentProjectorTest extends ProjectionTestCase
{
    public function test_a_captured_card_payment_is_projected(): void
    {
        $payment = $this->initiate('pay-1', function (Payment $payment): void {
            $payment->capture(
                Money::of('100.00', 'GBP'),
                new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_1'),
                'evt_1',
                Instant::of(1_800_000_000),
            );
        });
        $this->project($payment);

        $row = BillingPayment::query()->findOrFail('pay-1');
        self::assertSame('ord-1', $row->order_id);
        self::assertSame('acme', $row->provider);
        self::assertSame(MethodFamily::Instant->value, $row->family);
        self::assertSame(PaymentState::Captured->value, $row->status);
        self::assertSame(10_000, $row->amount);
        self::assertSame('GBP', $row->currency);
        self::assertNull($row->failure_reason);
    }

    public function test_a_failed_payment_keeps_the_provider_s_reason(): void
    {
        $payment = $this->initiate('pay-2', function (Payment $payment): void {
            $payment->fail(
                new GatewayError(Provider::fromString('acme'), 'card_declined', 'The card was declined.', false, new None),
                'evt_2',
            );
        });
        $this->project($payment);

        $row = BillingPayment::query()->findOrFail('pay-2');
        self::assertSame(PaymentState::Failed->value, $row->status);
        self::assertSame('The card was declined.', $row->failure_reason);
    }

    /**
     * @param  callable(Payment): void  $then
     */
    private function initiate(string $paymentId, callable $then): PaymentId
    {
        $id = PaymentId::fromString($paymentId);

        $this->recording(function () use ($id, $then): void {
            $payment = Payment::initiate(new InitiatePayment(
                $id,
                MethodFamily::Instant,
                Money::of('100.00', 'GBP'),
                Provider::fromString('acme'),
                new Some(OrderId::fromString('ord-1')),
                new None,
            ));
            $then($payment);
            $this->resolve(PaymentRepository::class)->persist($payment);
        });

        return $id;
    }
}
