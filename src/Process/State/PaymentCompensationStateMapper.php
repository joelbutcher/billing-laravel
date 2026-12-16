<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationPhase;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationState;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

final readonly class PaymentCompensationStateMapper implements StateMapper
{
    public function __construct(private PendingMovementMapper $movements = new PendingMovementMapper) {}

    public function stateClass(): string
    {
        return PaymentCompensationState::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof PaymentCompensationState) {
            throw NoStateMapper::mismatch(PaymentCompensationState::class, $state::class);
        }

        return [
            'phase' => Values::enum($state->phase),
            'payment' => Values::option($state->payment, Values::id(...)),
            'order' => Values::option($state->order, Values::id(...)),
            'disputed' => Values::option($state->disputed, Values::money(...)),
            'commanded' => Values::option($state->commanded, Values::money(...)),
            'disputed_at' => Values::option($state->disputedAt, Values::instant(...)),
            'deadline' => Values::option($state->deadline, Values::id(...)),
            'allocation' => Values::option($state->allocation, Values::id(...)),
            'movement' => Values::option($state->movement, $this->movements->toArray(...)),
            'resolution' => Values::option($state->resolution, static fn (string $resolution): string => $resolution),
            'handled' => Values::ids($state->handled),
            'causation' => Values::option($state->causation, static fn (string $causation): string => $causation),
            'outcome' => Values::option($state->outcome, Values::enum(...)),
        ];
    }

    public function fromArray(array $data): PaymentCompensationState
    {
        $fields = new Fields(PaymentCompensationState::class, $data);

        return new PaymentCompensationState(
            $fields->enum(PaymentCompensationPhase::class, 'phase'),
            $fields->optionalId(PaymentId::class, 'payment'),
            $fields->optionalId(OrderId::class, 'order'),
            $fields->optionalMoney('disputed'),
            $fields->optionalMoney('commanded'),
            $fields->optionalInstant('disputed_at'),
            $fields->optionalId(DeadlineId::class, 'deadline'),
            $fields->optionalId(AllocationId::class, 'allocation'),
            $fields->optionalNested('movement', $this->movements->fromArray(...)),
            $fields->optionalString('resolution'),
            $fields->ids(EventId::class, 'handled'),
            $fields->optionalString('causation'),
            $fields->optionalEnum(DisputeOutcome::class, 'outcome'),
        );
    }
}
