<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\RefundCoordinationState;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

/**
 * Stores the refunds in the order they were raised, which is the order the saga settles them in.
 */
final readonly class RefundCoordinationStateMapper implements StateMapper
{
    public function __construct(private PendingRefundMapper $refunds = new PendingRefundMapper) {}

    public function stateClass(): string
    {
        return RefundCoordinationState::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof RefundCoordinationState) {
            throw NoStateMapper::mismatch(RefundCoordinationState::class, $state::class);
        }

        return [
            'payment' => Values::option($state->payment, Values::id(...)),
            'order' => Values::option($state->order, Values::id(...)),
            'refunds' => Values::map($state->refunds, $this->refunds->toArray(...)),
            'accounted_by' => Values::ids($state->accountedBy),
        ];
    }

    public function fromArray(array $data): RefundCoordinationState
    {
        $fields = new Fields(RefundCoordinationState::class, $data);

        return new RefundCoordinationState(
            $fields->optionalId(PaymentId::class, 'payment'),
            $fields->optionalId(OrderId::class, 'order'),
            $fields->nestedMap('refunds', $this->refunds->fromArray(...)),
            $fields->ids(EventId::class, 'accounted_by'),
        );
    }
}
