<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands\Handlers;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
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
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Laravel\Commands\Addressing;
use JoelButcher\Billing\Laravel\Commands\CommandHandler;
use JoelButcher\Billing\Laravel\Exceptions\UnhandledCommand;

/**
 * Applies the Payments commands to payment streams. `InitiatePayment` creates the stream; every
 * other command retrieves the payment, calls the method it names and persists the result.
 *
 * These record what a provider did. They never call the provider: `VoidAuthorization` records the
 * void, and releasing the hold at the provider is the caller's step, taken through the gateway's
 * `SupportsAuthorizeCapture::void()`.
 */
final readonly class PaymentsHandler implements CommandHandler
{
    public function __construct(private PaymentRepository $payments) {}

    public function target(): string
    {
        return PaymentId::class;
    }

    public function handles(): array
    {
        return [
            InitiatePayment::class,
            RequireAction::class,
            AuthorizePayment::class,
            IncrementAuthorization::class,
            ReverseAuthorization::class,
            RequestCapture::class,
            CapturePayment::class,
            SubmitCollection::class,
            ConfirmCollection::class,
            FailPayment::class,
            VoidAuthorization::class,
            ExpireAuthorization::class,
            DisputePayment::class,
            ResolveDispute::class,
            ChargeDisputeFee::class,
            RecordNetworkTransaction::class,
            AttachMandateReference::class,
            RevokeMandate::class,
        ];
    }

    public function handle(AggregateRootId $target, object $command, ?string $effectKey = null): void
    {
        if ($command instanceof InitiatePayment) {
            Addressing::assertSame($target, $command->paymentId, $command);
            $this->payments->persist(Payment::initiate($command));

            return;
        }

        $payment = $this->payments->retrieve($target);

        match (true) {
            $command instanceof RequireAction => $payment->requireAction($command->reference),
            $command instanceof AuthorizePayment => $payment->authorize($command->authorizedAmount, $command->terms, $command->authorization),
            $command instanceof IncrementAuthorization => $payment->incrementAuthorization($command->additionalAmount, $command->authorization),
            $command instanceof ReverseAuthorization => $payment->reverseAuthorization($command->amount, $command->authorization),
            $command instanceof RequestCapture => $payment->requestCapture($command->amount),
            $command instanceof CapturePayment => $payment->capture($command->amount, $command->reference, $command->gatewayEventId, $command->occurredAt),
            $command instanceof SubmitCollection => $payment->submit($command->reference),
            $command instanceof ConfirmCollection => $payment->confirm($command->amount, $command->reference, $command->gatewayEventId, $command->occurredAt),
            $command instanceof FailPayment => $payment->fail($command->error, $command->gatewayEventId),
            $command instanceof VoidAuthorization => $payment->void($command->authorization),
            $command instanceof ExpireAuthorization => $payment->expireAuthorization($command->expiredAt),
            $command instanceof DisputePayment => $payment->dispute($command->amount, $command->reference, $command->gatewayEventId, $command->occurredAt),
            $command instanceof ResolveDispute => $payment->resolveDispute($command->outcome, $command->gatewayEventId),
            $command instanceof ChargeDisputeFee => $payment->chargeDisputeFee($command->fee, $command->reference, $command->gatewayEventId, $command->occurredAt),
            $command instanceof RecordNetworkTransaction => $payment->recordNetworkTransaction($command->networkTransaction),
            $command instanceof AttachMandateReference => $payment->attachMandateReference($command->mandate),
            $command instanceof RevokeMandate => $payment->revokeMandate(),
            default => throw UnhandledCommand::for($command::class, $target::class),
        };

        $this->payments->persist($payment);
    }
}
