<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceReturnState;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;
use Psl\Vec;

/**
 * Stores every return a lender advance return saga has planned, the ones still outstanding, and what
 * the advance has left on each allocation. Losing any of it would let two returns take the same money.
 */
final readonly class LenderAdvanceReturnStateMapper implements StateMapper
{
    public function __construct(private LenderAdvanceStateMapper $returns = new LenderAdvanceStateMapper) {}

    public function stateClass(): string
    {
        return LenderAdvanceReturnState::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof LenderAdvanceReturnState) {
            throw NoStateMapper::mismatch(LenderAdvanceReturnState::class, $state::class);
        }

        return [
            'advance' => Values::option($state->advance, Values::id(...)),
            'remaining' => Values::map($state->remaining, Values::money(...)),
            'returns' => Vec\map($state->returns, $this->returns->toArray(...)),
            'planned' => $state->planned,
        ];
    }

    public function fromArray(array $data): LenderAdvanceReturnState
    {
        $fields = new Fields(LenderAdvanceReturnState::class, $data);

        return new LenderAdvanceReturnState(
            $fields->optionalId(LenderAdvanceId::class, 'advance'),
            $fields->moneyMap('remaining'),
            $fields->nestedList('returns', $this->returns->fromArray(...)),
            $fields->strings('planned'),
        );
    }
}
