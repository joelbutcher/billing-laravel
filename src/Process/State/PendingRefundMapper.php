<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Process\PendingRefund;
use JoelButcher\Billing\Contracts\Process\RefundOutcome;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

/**
 * Stores a PendingRefund: one refund a refund coordination saga is following.
 */
final readonly class PendingRefundMapper implements StateMapper
{
    public function __construct(private PendingMovementMapper $movements = new PendingMovementMapper) {}

    public function stateClass(): string
    {
        return PendingRefund::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof PendingRefund) {
            throw NoStateMapper::mismatch(PendingRefund::class, $state::class);
        }

        return [
            'refund' => Values::id($state->refund),
            'outcome' => Values::enum($state->outcome),
            'requested' => Values::money($state->requested),
            'deadline' => Values::option($state->deadline, Values::id(...)),
            'allocation' => Values::option($state->allocation, Values::id(...)),
            'movement' => Values::option($state->movement, $this->movements->toArray(...)),
            'reversed' => Values::option($state->reversed, Values::money(...)),
            'paid_out_at' => Values::option($state->paidOutAt, Values::instant(...)),
            'causation' => Values::option($state->causation, static fn (string $causation): string => $causation),
            'reversed_at' => Values::option($state->reversedAt, Values::instant(...)),
            'restoration' => Values::option($state->restoration, $this->movements->toArray(...)),
        ];
    }

    public function fromArray(array $data): PendingRefund
    {
        $fields = new Fields(PendingRefund::class, $data);

        return new PendingRefund(
            $fields->id(RefundId::class, 'refund'),
            $fields->enum(RefundOutcome::class, 'outcome'),
            $fields->money('requested'),
            $fields->optionalId(DeadlineId::class, 'deadline'),
            $fields->optionalId(AllocationId::class, 'allocation'),
            $fields->optionalNested('movement', $this->movements->fromArray(...)),
            $fields->optionalMoney('reversed'),
            $fields->optionalInstant('paid_out_at'),
            $fields->optionalString('causation'),
            $fields->optionalInstant('reversed_at'),
            $fields->optionalNested('restoration', $this->movements->fromArray(...)),
        );
    }
}
