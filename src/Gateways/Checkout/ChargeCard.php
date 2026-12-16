<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways\Checkout;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Ports\Gateway\ChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayRegistry;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsInstantCharge;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\FailPayment;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\GatewayNotConfigured;
use JoelButcher\Billing\Laravel\Gateways\StreamWorkflows;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\ReferenceConflict;
use Psr\Log\LoggerInterface;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Takes an instant card payment for an order, in the order's own workflow.
 *
 * 1. It opens the payment (`billing.payment.initiated`, instant family), so no charge is ever made
 *    without a record of it.
 * 2. It asks the provider's SupportsInstantCharge adapter to charge, with the idempotency key
 *    `charge:{paymentId}`, so a retried request cannot charge twice.
 * 3. On an acknowledgement it records the ack's reference in `billing_gateway_references`, which is
 *    how the provider's webhook finds the payment. The ack is not the money: the capture arrives by
 *    webhook.
 * 4. On a refusal it fails the payment and answers with the reason. A retry is a new payment.
 *
 * **A reference that already belongs to another payment is refused after the money has moved.**
 * The payment is left open rather than failed, because the provider did take the charge, and the
 * conflict is logged as critical, naming the payment and the reference, for a person to settle.
 *
 * It runs under the correlation of the order's stream, whatever the request's own is, so the
 * settlement saga following the order sees the payment.
 */
final readonly class ChargeCard
{
    /**
     * The critical log message written when a charge was taken but its reference already belongs to
     * another payment. Its context names `payment_id` and the reference's `provider`, `kind` and
     * `reference`, plus the streams and tenants on both sides of the conflict.
     */
    public const string REFERENCE_CONFLICT = 'A card charge was taken but its reference already belongs to another payment. Reconcile it by hand.';

    public function __construct(
        private CommandBus $commands,
        private GatewayRegistry $gateways,
        private GatewayReferences $references,
        private IdGenerator $ids,
        private StreamWorkflows $workflows,
        private TenantContext $tenants,
        private CorrelationContext $correlations,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param  ExternalRef  $paymentMethod  the provider's token for the card, never a card number
     * @return Result<PaymentId, CheckoutRefused>
     *
     * @throws GatewayNotConfigured when the provider has no SupportsInstantCharge adapter
     */
    public function charge(OrderId $order, Money $amount, Provider $provider, ExternalRef $paymentMethod): Result
    {
        return $this->workflows->correlationOf($this->tenants->current(), $order->toString())->mapOrElse(
            static fn (): Result => Err(CheckoutRefused::unknownOrder($order)),
            fn (CorrelationId $workflow): Result => $this->correlations->within(
                $workflow,
                fn (): Result => $this->chargeWithin($order, $amount, $provider, $paymentMethod),
            ),
        );
    }

    /**
     * @return Result<PaymentId, CheckoutRefused>
     */
    private function chargeWithin(OrderId $order, Money $amount, Provider $provider, ExternalRef $paymentMethod): Result
    {
        $gateway = $this->gateways->forCapability(SupportsInstantCharge::class, $provider);

        $payment = PaymentId::fromString($this->ids->ulid());
        $key = 'charge:'.$payment->toString();

        $this->commands->dispatch(AddressedCommand::of($payment, new InitiatePayment(
            $payment,
            MethodFamily::Instant,
            $amount,
            $provider,
            new Some($order),
            new Some(new PaymentMethodToken($paymentMethod)),
        )));

        return $gateway->charge(new ChargeRequest($amount, $paymentMethod, new None, new None, IdempotencyKey::fromString($key)))->match(
            function (GatewayError $error) use ($payment, $key): Result {
                $this->commands->dispatch(AddressedCommand::of($payment, new FailPayment($error, $key)));

                return Err(CheckoutRefused::gateway($error));
            },
            fn (GatewayAck $ack): Result => $this->references->recordUnlessConflicting($ack->ref, $payment)->match(
                function (ReferenceConflict $conflict) use ($payment): Result {
                    $this->logger->critical(
                        self::REFERENCE_CONFLICT,
                        ['payment_id' => $payment->toString(), ...$conflict->context()],
                    );

                    return Err(CheckoutRefused::conflictingReference());
                },
                static fn (): Result => Ok($payment),
            ),
        );
    }
}
