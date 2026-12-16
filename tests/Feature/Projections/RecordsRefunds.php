<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRepository;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Infra\Refunds\Refund;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Option\Some;

/**
 * Records a captured £100 payment and refunds against it through the bound repositories, in the
 * current tenant, ready to be projected.
 *
 * @mixin ProjectionTestCase
 */
trait RecordsRefunds
{
    private function capturedPayment(string $paymentId): PaymentId
    {
        $id = PaymentId::fromString($paymentId);

        $this->recording(function () use ($id): void {
            $payment = Payment::initiate(new InitiatePayment(
                $id,
                MethodFamily::Instant,
                Money::of('100.00', 'GBP'),
                Provider::fromString('acme'),
                new Some(OrderId::fromString('ord-1')),
                new None,
            ));
            $payment->capture(Money::of('100.00', 'GBP'), new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_'.$id->value), 'evt_'.$id->value, Instant::of(1_800_000_000));
            $this->resolve(PaymentRepository::class)->persist($payment);
        });

        return $id;
    }

    /**
     * @param  Option<LineId>  $line
     */
    private function request(RefundId $refund, PaymentId $payment, string $amount, Option $line = new None): void
    {
        $this->recording(function () use ($refund, $payment, $amount, $line): void {
            Refund::request(new RequestRefund(
                $refund,
                RefundedCharge::of($payment, TransactionId::fromString('txn-'.$payment->value), new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_'.$payment->value)),
                Money::of($amount, 'GBP'),
                RefundReason::CustomerRequest,
                new ChargeRefundability(Money::of('100.00', 'GBP'), Money::zero('GBP')),
                RefundRoute::toGateway(),
                $line,
            ))->match(
                static fn () => self::fail('The refund request was refused.'),
                fn (Refund $r) => $this->resolve(RefundRepository::class)->persist($r),
            );
        });
    }

    /**
     * @param  callable(Refund): void  $then
     */
    private function continue(RefundId $id, callable $then): void
    {
        $this->recording(function () use ($id, $then): void {
            $repository = $this->resolve(RefundRepository::class);
            $refund = $repository->retrieve($id);
            self::assertInstanceOf(Refund::class, $refund);
            $then($refund);
            $repository->persist($refund);
        });
    }

    private static function ack(string $reference, int $second): GatewayAck
    {
        return new GatewayAck(new ExternalRef(Provider::fromString('acme'), 'refund', $reference), Instant::of(1_800_000_000 + $second));
    }
}
