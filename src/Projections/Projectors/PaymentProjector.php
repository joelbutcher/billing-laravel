<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Projectors;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Core\Payments\Event\MandateReferenceAttached;
use JoelButcher\Billing\Core\Payments\Event\MandateRevoked;
use JoelButcher\Billing\Core\Payments\Event\PaymentActionRequired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationExpired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorized;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptureRequested;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\Event\PaymentSubmitted;
use JoelButcher\Billing\Core\Payments\Event\PaymentVoided;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\Models\BillingPayment;
use JoelButcher\Billing\Laravel\Projections\Projector;
use JoelButcher\Billing\Laravel\Projections\Values;

/**
 * Keeps `billing_payments`: each payment's provider, method family, amount and state, and the
 * provider's message when it failed. While a capture has been asked of the provider and not yet
 * reported, `capture_requested` holds its amount. A payment collected under a direct-debit mandate
 * keeps the provider's mandate reference in `mandate_reference` until the mandate is revoked.
 */
final readonly class PaymentProjector implements Projector
{
    public function __construct(
        private TenantContext $tenants,
    ) {}

    public function name(): string
    {
        return 'payments';
    }

    public function handles(): array
    {
        return [
            PaymentInitiated::class,
            PaymentActionRequired::class,
            PaymentAuthorized::class,
            PaymentCaptureRequested::class,
            PaymentCaptured::class,
            PaymentSubmitted::class,
            PaymentConfirmed::class,
            PaymentFailed::class,
            PaymentVoided::class,
            PaymentAuthorizationExpired::class,
            PaymentDisputed::class,
            PaymentDisputeResolved::class,
            MandateReferenceAttached::class,
            MandateRevoked::class,
        ];
    }

    public function project(Message $message): void
    {
        $payment = Messages::stream($message);
        $event = $message->payload();

        match (true) {
            $event instanceof PaymentInitiated => BillingPayment::query()->insert([
                'payment_id' => $payment,
                'order_id' => $event->orderId->map(static fn (OrderId $order): string => $order->value)->unwrapOr(null),
                'provider' => $event->provider->toString(),
                'family' => $event->family->value,
                'status' => PaymentState::Initiated->value,
                'currency' => $event->amount->getCurrency()->getCurrencyCode(),
                'amount' => Values::minor($event->amount),
                'tenant_id' => $this->tenants->current()->toString(),
            ]),
            $event instanceof PaymentActionRequired => $this->moveTo($payment, PaymentState::RequiresAction),
            $event instanceof PaymentAuthorized => $this->moveTo($payment, PaymentState::Authorized),
            $event instanceof PaymentCaptureRequested => BillingPayment::query()->whereKey($payment)->update(['capture_requested' => Values::minor($event->amount)]),
            $event instanceof PaymentCaptured => $this->moveTo($payment, PaymentState::Captured, ['capture_requested' => null]),
            $event instanceof PaymentSubmitted => $this->moveTo($payment, PaymentState::Submitted),
            $event instanceof PaymentConfirmed => $this->moveTo($payment, PaymentState::Confirmed),
            $event instanceof PaymentFailed => $this->moveTo($payment, PaymentState::Failed, ['failure_reason' => $event->error->message]),
            $event instanceof PaymentVoided => $this->moveTo($payment, PaymentState::Voided),
            $event instanceof PaymentAuthorizationExpired => $this->moveTo($payment, PaymentState::AuthorizationExpired),
            $event instanceof PaymentDisputed => $this->moveTo($payment, PaymentState::Disputed, [
                'disputed_from' => BillingPayment::query()->whereKey($payment)->value('status'),
            ]),
            $event instanceof PaymentDisputeResolved => $this->resolveDispute($payment, $event->outcome),
            $event instanceof MandateReferenceAttached => BillingPayment::query()->whereKey($payment)->update(['mandate_reference' => $event->mandate->ref->id]),
            $event instanceof MandateRevoked => BillingPayment::query()->whereKey($payment)->update(['mandate_reference' => null]),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function moveTo(string $payment, PaymentState $state, array $columns = []): void
    {
        BillingPayment::query()->whereKey($payment)->update(['status' => $state->value, ...$columns]);
    }

    /**
     * A won dispute returns the payment to the state it was disputed from; a lost one leaves it
     * lost.
     */
    private function resolveDispute(string $payment, DisputeOutcome $outcome): void
    {
        if ($outcome === DisputeOutcome::Lost) {
            $this->moveTo($payment, PaymentState::DisputeLost);

            return;
        }

        $from = BillingPayment::query()->whereKey($payment)->value('disputed_from');

        if (is_string($from)) {
            BillingPayment::query()->whereKey($payment)->update(['status' => $from]);
        }
    }
}
