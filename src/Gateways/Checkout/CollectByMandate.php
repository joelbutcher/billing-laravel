<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways\Checkout;

use Brick\DateTime\LocalDate;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\CollectionRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayRegistry;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsMandates;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\AttachMandateReference;
use JoelButcher\Billing\Core\Payments\Command\FailPayment;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Payments\Command\SubmitCollection;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\GatewayNotConfigured;
use JoelButcher\Billing\Laravel\Exceptions\MismatchedMandateProvider;
use JoelButcher\Billing\Laravel\Gateways\StreamWorkflows;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\ReferenceConflict;
use Psr\Log\LoggerInterface;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Option\Some;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Collects an order's payment by direct debit, under a mandate the customer has already set up
 * with the provider, in the order's own workflow.
 *
 * 1. It opens the payment (`billing.payment.initiated`, mandate family) and attaches the mandate to it
 *    (`billing.payment.mandate_reference_attached`), so no collection is ever asked for without a record of it.
 * 2. It asks the provider's SupportsMandates adapter to collect, with the idempotency key
 *    `collect:{paymentId}`, so a retried request cannot collect twice.
 * 3. On an acknowledgement it records the collection's reference, of kind `collection`, which is
 *    how the provider's webhooks find the payment, and records the submission
 *    (`billing.payment.submitted`). The ack is not the money: the scheme confirms or fails the collection
 *    by webhook, often days later, and the direct-debit saga raises
 *    DirectDebitConfirmationOverdue if it takes longer than the configured window.
 * 4. On a refusal it fails the payment and answers with the reason. The saga then asks for another
 *    way to pay with FallbackPaymentMethodRequested. A retry is a new payment.
 *
 * **A reference that already belongs to another payment is refused after the provider accepted
 * the collection.** The payment is left open rather than failed, because the collection may yet be
 * taken, and the conflict is logged as critical, naming the payment and the reference, for a
 * person to settle.
 */
final readonly class CollectByMandate
{
    /**
     * The critical log message written when a collection was submitted but its reference already
     * belongs to another payment. Its context names `payment_id` and the reference's `provider`,
     * `kind` and `reference`, plus the streams and tenants on both sides of the conflict.
     */
    public const string REFERENCE_CONFLICT = 'A direct-debit collection was submitted but its reference already belongs to another payment. Reconcile it by hand.';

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
     * @param  ExternalRef  $mandate  the provider's reference for the customer's mandate, never
     *                                bank details
     * @param  LocalDate|null  $chargeDate  the day to collect on, where the scheme lets you choose;
     *                                      the provider's earliest date otherwise
     * @return Result<PaymentId, CheckoutRefused>
     *
     * @throws GatewayNotConfigured when the provider has no SupportsMandates adapter
     * @throws MismatchedMandateProvider when another provider issued the mandate
     */
    public function collect(OrderId $order, Money $amount, Provider $provider, ExternalRef $mandate, ?LocalDate $chargeDate = null): Result
    {
        if (! $mandate->provider->equals($provider)) {
            throw MismatchedMandateProvider::for($mandate, $provider);
        }

        return $this->workflows->correlationOf($this->tenants->current(), $order->toString())->mapOrElse(
            static fn (): Result => Err(CheckoutRefused::unknownOrder($order)),
            fn (CorrelationId $workflow): Result => $this->correlations->within(
                $workflow,
                fn (): Result => $this->collectWithin($order, $amount, $provider, $mandate, $chargeDate === null ? new None : new Some($chargeDate)),
            ),
        );
    }

    /**
     * @param  Option<LocalDate>  $chargeDate
     * @return Result<PaymentId, CheckoutRefused>
     */
    private function collectWithin(OrderId $order, Money $amount, Provider $provider, ExternalRef $mandate, Option $chargeDate): Result
    {
        $gateway = $this->gateways->forCapability(SupportsMandates::class, $provider);

        $payment = PaymentId::fromString($this->ids->ulid());
        $key = 'collect:'.$payment->toString();

        $this->commands->dispatch(AddressedCommand::of($payment, new InitiatePayment(
            $payment,
            MethodFamily::Mandate,
            $amount,
            $provider,
            new Some($order),
            new None,
        )));
        $this->commands->dispatch(AddressedCommand::of($payment, new AttachMandateReference(new MandateReference($mandate))));

        $request = new CollectionRequest($amount, $mandate, $chargeDate, new None, IdempotencyKey::fromString($key));

        return $gateway->collect($request)->match(
            function (GatewayError $error) use ($payment, $key): Result {
                $this->commands->dispatch(AddressedCommand::of($payment, new FailPayment($error, $key)));

                return Err(CheckoutRefused::gateway($error));
            },
            function (GatewayAck $ack) use ($payment): Result {
                $collection = new ExternalRef($ack->ref->provider, 'collection', $ack->ref->id);

                return $this->references->recordUnlessConflicting($collection, $payment)->match(
                    function (ReferenceConflict $conflict) use ($payment): Result {
                        $this->logger->critical(self::REFERENCE_CONFLICT, ['payment_id' => $payment->toString(), ...$conflict->context()]);

                        return Err(CheckoutRefused::conflictingReference());
                    },
                    function () use ($payment, $collection): Result {
                        $this->commands->dispatch(AddressedCommand::of($payment, new SubmitCollection($collection)));

                        return Ok($payment);
                    },
                );
            },
        );
    }
}
