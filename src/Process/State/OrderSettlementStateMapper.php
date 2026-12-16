<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\SettlementPhase;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;
use Psl\Vec;

final readonly class OrderSettlementStateMapper implements StateMapper
{
    public function __construct(
        private PendingFundingMapper $funding = new PendingFundingMapper,
        private PendingMovementMapper $movements = new PendingMovementMapper,
        private ShortfallClaimMapper $claims = new ShortfallClaimMapper,
    ) {}

    public function stateClass(): string
    {
        return OrderSettlementState::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof OrderSettlementState) {
            throw NoStateMapper::mismatch(OrderSettlementState::class, $state::class);
        }

        return [
            'phase' => Values::enum($state->phase),
            'order' => Values::option($state->order, Values::id(...)),
            'amount_due' => Values::option($state->amountDue, Values::money(...)),
            'deadline' => Values::option($state->deadline, Values::id(...)),
            'balance' => Values::option($state->balance, Values::id(...)),
            'offered' => Values::option($state->offered, Values::money(...)),
            'applications' => $state->applications,
            'funders' => $state->funders,
            'collected_by' => $state->collectedBy,
            'awaiting' => Vec\map($state->awaiting, $this->funding->toArray(...)),
            'terminated' => $state->terminated,
            'allocation' => Values::option($state->allocation, Values::id(...)),
            'movements' => Values::map($state->movements, $this->movements->toArray(...)),
            'draw_owed' => $state->drawOwed,
            'shortfall' => Values::option($state->shortfall, $this->claims->toArray(...)),
            'suspended' => $state->suspended,
            'suspension_version' => $state->suspensionVersion,
            'expiry_held' => $state->expiryHeld,
        ];
    }

    public function fromArray(array $data): OrderSettlementState
    {
        $fields = new Fields(OrderSettlementState::class, $data);

        return new OrderSettlementState(
            $fields->enum(SettlementPhase::class, 'phase'),
            $fields->optionalId(OrderId::class, 'order'),
            $fields->optionalMoney('amount_due'),
            $fields->optionalId(DeadlineId::class, 'deadline'),
            $fields->optionalId(CustomerBalanceId::class, 'balance'),
            $fields->optionalMoney('offered'),
            $fields->strings('applications'),
            $fields->strings('funders'),
            $fields->strings('collected_by'),
            $fields->nestedList('awaiting', $this->funding->fromArray(...)),
            $fields->strings('terminated'),
            $fields->optionalId(AllocationId::class, 'allocation'),
            $fields->nestedMap('movements', $this->movements->fromArray(...)),
            $fields->bool('draw_owed'),
            $fields->optionalNested('shortfall', $this->claims->fromArray(...)),
            $fields->bool('suspended'),
            $fields->count('suspension_version'),
            $fields->bool('expiry_held'),
        );
    }
}
