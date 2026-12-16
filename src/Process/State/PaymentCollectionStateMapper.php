<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionPhase;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

final readonly class PaymentCollectionStateMapper implements StateMapper
{
    public function __construct(private PendingMovementMapper $movements = new PendingMovementMapper) {}

    public function stateClass(): string
    {
        return PaymentCollectionState::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof PaymentCollectionState) {
            throw NoStateMapper::mismatch(PaymentCollectionState::class, $state::class);
        }

        return [
            'phase' => Values::enum($state->phase),
            'payment' => Values::option($state->payment, Values::id(...)),
            'order' => Values::option($state->order, Values::id(...)),
            'expected' => Values::option($state->expected, Values::money(...)),
            'authorization' => Values::option($state->authorization, Values::externalRef(...)),
            'deadline' => Values::option($state->deadline, Values::id(...)),
            'allocation' => Values::option($state->allocation, Values::id(...)),
            'movement' => Values::option($state->movement, $this->movements->toArray(...)),
            'collected' => Values::option($state->collected, Values::money(...)),
            'collected_by' => $state->collectedBy,
        ];
    }

    public function fromArray(array $data): PaymentCollectionState
    {
        $fields = new Fields(PaymentCollectionState::class, $data);

        return new PaymentCollectionState(
            $fields->enum(PaymentCollectionPhase::class, 'phase'),
            $fields->optionalId(PaymentId::class, 'payment'),
            $fields->optionalId(OrderId::class, 'order'),
            $fields->optionalMoney('expected'),
            $fields->optionalExternalRef('authorization'),
            $fields->optionalId(DeadlineId::class, 'deadline'),
            $fields->optionalId(AllocationId::class, 'allocation'),
            $fields->optionalNested('movement', $this->movements->fromArray(...)),
            $fields->optionalMoney('collected'),
            $fields->strings('collected_by'),
        );
    }
}
