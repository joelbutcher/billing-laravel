<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Projectors;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Core\Refunds\Event\RefundFailed;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
use JoelButcher\Billing\Core\Refunds\Event\RefundSubmittedToGateway;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\Models\BillingPayment;
use JoelButcher\Billing\Laravel\Projections\Models\BillingRefund;
use JoelButcher\Billing\Laravel\Projections\Projector;
use JoelButcher\Billing\Laravel\Projections\Values;

/**
 * Keeps `billing_refunds`: each refund's payment, amount, route and state, when it was requested and
 * settled, and the provider's message when it failed or was reversed after it had succeeded.
 *
 * A refund event does not name its order, so the order is read from the payments read model when
 * the refund is requested, and left null if that payment has not been projected yet.
 *
 * RefundPayment writes a refund's row as soon as it is requested, so a requested refund whose row
 * is already there is left as it is, and never moved back from a later state. Every other event
 * sets a state, so delivering one twice changes nothing.
 */
final readonly class RefundProjector implements Projector
{
    public function __construct(
        private TenantContext $tenants,
    ) {}

    public function name(): string
    {
        return 'refunds';
    }

    public function handles(): array
    {
        return [
            RefundRequested::class,
            RefundSubmittedToGateway::class,
            RefundSucceeded::class,
            RefundFailed::class,
            RefundReversed::class,
        ];
    }

    public function project(Message $message): void
    {
        $refund = Messages::stream($message);
        $event = $message->payload();

        match (true) {
            $event instanceof RefundRequested => $this->request($refund, $event, $message),
            $event instanceof RefundSubmittedToGateway => $this->moveTo($refund, RefundState::SubmittedToGateway),
            $event instanceof RefundSucceeded => $this->moveTo($refund, RefundState::Succeeded, [
                'settled_at' => Values::timestamp($event->occurredAt),
            ]),
            $event instanceof RefundFailed => $this->moveTo($refund, RefundState::Failed, [
                'failure_reason' => $event->error->message,
            ]),
            $event instanceof RefundReversed => $this->moveTo($refund, RefundState::Reversed, [
                'failure_reason' => $event->error->message,
            ]),
            default => null,
        };
    }

    private function request(string $refund, RefundRequested $event, Message $message): void
    {
        $payment = $event->charge->payment->value;

        BillingRefund::query()->insertOrIgnore([
            'refund_id' => $refund,
            'payment_id' => $payment,
            'order_id' => BillingPayment::query()->whereKey($payment)->value('order_id'),
            'line_id' => $event->line->map(static fn (LineId $line): string => $line->value)->unwrapOr(null),
            'currency' => $event->amount->getCurrency()->getCurrencyCode(),
            'amount' => Values::minor($event->amount),
            'route' => $event->route->destination->value,
            'state' => RefundState::Requested->value,
            'requested_at' => Values::timestamp(Messages::recordedAt($message)),
            'tenant_id' => $this->tenants->current()->toString(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function moveTo(string $refund, RefundState $state, array $columns = []): void
    {
        BillingRefund::query()->whereKey($refund)->update(['state' => $state->value, ...$columns]);
    }
}
