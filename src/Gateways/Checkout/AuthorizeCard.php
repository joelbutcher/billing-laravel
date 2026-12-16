<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways\Checkout;

use Brick\Money\Money;
use Closure;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Contracts\Ports\Gateway\AuthorizeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayRegistry;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsAuthorizeCapture;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\AuthorizePayment;
use JoelButcher\Billing\Core\Payments\Command\FailPayment;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Payments\Command\RequestCapture;
use JoelButcher\Billing\Core\Payments\Command\VoidAuthorization;
use JoelButcher\Billing\Core\Payments\PaymentLifecycle;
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
 * Takes a card payment in two steps: a hold on the card now, and the money later, in the order's
 * own workflow.
 *
 * - authorize() opens the payment (`billing.payment.initiated`, auth-capture family) and asks the
 *   provider's SupportsAuthorizeCapture adapter for a hold, with the idempotency key
 *   `authorize:{paymentId}`. On an acknowledgement it records the hold (`billing.payment.authorized`) and
 *   its reference, of kind `authorization`; on a refusal it fails the payment and answers with
 *   the reason.
 * - capture() records the instruction (`billing.payment.capture_requested`) and asks the provider to
 *   capture, in full or in part, recording the provider's reference of kind `capture`. The money
 *   is not captured until the provider says so by webhook.
 * - void() asks the provider to release the hold and then records the release
 *   (`billing.payment.voided`). It only releases an authorization nothing has been captured from.
 *
 * What a partial capture leaves of the hold is the authorization terms' business: in a
 * single-capture programme the rest is released by the capture itself, and where the terms keep
 * the hold open after a partial capture, the rest stays available to capture() but void() does not
 * release it. Once anything has been captured, void() answers CheckoutRefused::nothingToVoid().
 *
 * Capture and void find the payment by the authorization reference recorded for it, so they answer
 * CheckoutRefused::unknownPayment() for a payment never authorized here. An instruction the
 * payment's state cannot take, such as capturing beyond the hold, is a programmer error and is
 * refused by the payment with a DomainException before the provider is asked.
 *
 * **A reference that already belongs to another payment is refused after the provider acted.**
 * The payment is left as it was, and the conflict is logged as critical, naming the payment and
 * the reference, for a person to settle.
 */
final readonly class AuthorizeCard
{
    /**
     * The critical log message written when the provider acted but its reference already belongs
     * to another payment. Its context names `payment_id` and the reference's `provider`, `kind` and
     * `reference`, plus the streams and tenants on both sides of the conflict.
     */
    public const string REFERENCE_CONFLICT = 'A card authorization or capture was acknowledged but its reference already belongs to another payment. Reconcile it by hand.';

    public function __construct(
        private CommandBus $commands,
        private GatewayRegistry $gateways,
        private GatewayReferences $references,
        private PaymentRepository $payments,
        private IdGenerator $ids,
        private StreamWorkflows $workflows,
        private TenantContext $tenants,
        private CorrelationContext $correlations,
        private LoggerInterface $logger,
    ) {}

    /**
     * Places a hold for the amount on the card.
     *
     * @param  ExternalRef  $paymentMethod  the provider's token for the card, never a card number
     * @param  AuthorizationTerms  $terms  what the provider's programme allows of the hold, as the
     *                                     gateway adapter knows it
     * @return Result<PaymentId, CheckoutRefused>
     *
     * @throws GatewayNotConfigured when the provider has no SupportsAuthorizeCapture adapter
     */
    public function authorize(OrderId $order, Money $amount, Provider $provider, ExternalRef $paymentMethod, AuthorizationTerms $terms): Result
    {
        return $this->workflows->correlationOf($this->tenants->current(), $order->toString())->mapOrElse(
            static fn (): Result => Err(CheckoutRefused::unknownOrder($order)),
            fn (CorrelationId $workflow): Result => $this->correlations->within(
                $workflow,
                fn (): Result => $this->authorizeWithin($order, $amount, $provider, $paymentMethod, $terms),
            ),
        );
    }

    /**
     * Asks the provider to capture the amount of the payment's hold. The capture is recorded when
     * the provider reports it.
     *
     * The instruction (`billing.payment.capture_requested`) is recorded before the provider is asked. A
     * capture the provider refuses answers CheckoutRefused::gateway() and leaves the payment
     * authorized, so capture() can be called again; the payments read model keeps the refused
     * amount in `capture_requested` until a later capture is asked for or one lands.
     *
     * @return Result<null, CheckoutRefused>
     *
     * @throws GatewayNotConfigured when the provider has no SupportsAuthorizeCapture adapter
     */
    public function capture(PaymentId $payment, Money $amount): Result
    {
        return $this->withAuthorization($payment, function (ExternalRef $authorization) use ($payment, $amount): Result {
            $this->commands->dispatch(AddressedCommand::of($payment, new RequestCapture($amount)));

            return $this->gateway($authorization->provider)->capture($authorization, $amount)->match(
                static fn (GatewayError $error): Result => Err(CheckoutRefused::gateway($error)),
                fn (GatewayAck $ack): Result => $this->record($payment, self::kind($ack, 'capture')),
            );
        });
    }

    /**
     * Asks the provider to release the payment's hold, then records the release. A payment that
     * has been captured, in full or in part, voided or expired is refused with
     * CheckoutRefused::nothingToVoid(), without asking the provider.
     *
     * @return Result<null, CheckoutRefused>
     *
     * @throws GatewayNotConfigured when the provider has no SupportsAuthorizeCapture adapter
     */
    public function void(PaymentId $payment): Result
    {
        return $this->withAuthorization($payment, function (ExternalRef $authorization) use ($payment): Result {
            $current = $this->payments->retrieve($payment);

            if (! PaymentLifecycle::canTransition($current->family(), $current->state(), PaymentState::Voided)) {
                return Err(CheckoutRefused::nothingToVoid($payment));
            }

            return $this->gateway($authorization->provider)->void($authorization)->match(
                static fn (GatewayError $error): Result => Err(CheckoutRefused::gateway($error)),
                function () use ($payment, $authorization): Result {
                    $this->commands->dispatch(AddressedCommand::of($payment, new VoidAuthorization($authorization)));

                    return Ok(null);
                },
            );
        });
    }

    /**
     * @return Result<PaymentId, CheckoutRefused>
     */
    private function authorizeWithin(OrderId $order, Money $amount, Provider $provider, ExternalRef $paymentMethod, AuthorizationTerms $terms): Result
    {
        $gateway = $this->gateway($provider);

        $payment = PaymentId::fromString($this->ids->ulid());
        $key = 'authorize:'.$payment->toString();

        $this->commands->dispatch(AddressedCommand::of($payment, new InitiatePayment(
            $payment,
            MethodFamily::AuthCapture,
            $amount,
            $provider,
            new Some($order),
            new Some(new PaymentMethodToken($paymentMethod)),
        )));

        $request = new AuthorizeRequest($amount, $paymentMethod, new None, new None, new None, IdempotencyKey::fromString($key));

        return $gateway->authorize($request)->match(
            function (GatewayError $error) use ($payment, $key): Result {
                $this->commands->dispatch(AddressedCommand::of($payment, new FailPayment($error, $key)));

                return Err(CheckoutRefused::gateway($error));
            },
            function (GatewayAck $ack) use ($payment, $amount, $terms): Result {
                $authorization = self::kind($ack, 'authorization');

                return $this->record($payment, $authorization)->map(function () use ($payment, $amount, $terms, $authorization): PaymentId {
                    $this->commands->dispatch(AddressedCommand::of($payment, new AuthorizePayment($amount, $terms, $authorization)));

                    return $payment;
                });
            },
        );
    }

    /**
     * Runs the work with the payment's authorization reference, in the payment's tenant and
     * workflow, or refuses a payment with no authorization recorded.
     *
     * @param  Closure(ExternalRef): Result<null, CheckoutRefused>  $work
     * @return Result<null, CheckoutRefused>
     */
    private function withAuthorization(PaymentId $payment, Closure $work): Result
    {
        $tenant = $this->tenants->current();

        return $this->references->referenceOfType($payment, 'authorization', $tenant)
            ->andThen(fn (ExternalRef $authorization) => $this->workflows->correlationOf($tenant, $payment->toString())
                ->map(static fn (CorrelationId $workflow): array => [$authorization, $workflow]))
            ->mapOrElse(
                static fn (): Result => Err(CheckoutRefused::unknownPayment($payment)),
                /** @param array{ExternalRef, CorrelationId} $found */
                fn (array $found): Result => $this->correlations->within($found[1], static fn (): Result => $work($found[0])),
            );
    }

    /**
     * @throws GatewayNotConfigured
     */
    private function gateway(Provider $provider): SupportsAuthorizeCapture
    {
        return $this->gateways->forCapability(SupportsAuthorizeCapture::class, $provider);
    }

    /**
     * Records the reference against the payment, or logs and refuses one that belongs to another.
     *
     * @return Result<null, CheckoutRefused>
     */
    private function record(PaymentId $payment, ExternalRef $reference): Result
    {
        return $this->references->recordUnlessConflicting($reference, $payment)->mapErr(
            function (ReferenceConflict $conflict) use ($payment): CheckoutRefused {
                $this->logger->critical(self::REFERENCE_CONFLICT, ['payment_id' => $payment->toString(), ...$conflict->context()]);

                return CheckoutRefused::conflictingReference();
            },
        );
    }

    /**
     * The ack's reference under the kind it is recorded as, so capture and void, and the provider's
     * webhooks, find it whatever type the gateway adapter gave it.
     *
     * @param  non-empty-string  $kind
     */
    private static function kind(GatewayAck $ack, string $kind): ExternalRef
    {
        return new ExternalRef($ack->ref->provider, $kind, $ack->ref->id);
    }
}
