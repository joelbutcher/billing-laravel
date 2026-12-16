<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

/**
 * Stores what a lender-advance saga keeps about the one money fact it moves: an advance, or one
 * return of it.
 */
final readonly class LenderAdvanceStateMapper implements StateMapper
{
    public function __construct(private PendingMovementMapper $movements = new PendingMovementMapper) {}

    public function stateClass(): string
    {
        return LenderAdvanceState::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof LenderAdvanceState) {
            throw NoStateMapper::mismatch(LenderAdvanceState::class, $state::class);
        }

        return [
            'advance' => Values::option($state->advance, Values::id(...)),
            'fact' => Values::option($state->fact, Values::id(...)),
            'awaiting' => Values::map($state->awaiting, $this->movements->toArray(...)),
            'settled' => Values::map($state->settled, $this->movements->toArray(...)),
            'claimed' => Values::option($state->claimed, Values::money(...)),
            'commanded' => Values::option($state->commanded, Values::money(...)),
            'moved_at' => Values::option($state->movedAt, Values::instant(...)),
            'causation' => Values::option($state->causation, static fn (string $value): string => $value),
            'kind' => Values::option($state->kind, Values::enum(...)),
            'undone' => Values::option($state->undone, Values::money(...)),
            'reason' => Values::option($state->reason, static fn (EndingReason $reason): string => $reason->value),
        ];
    }

    public function fromArray(array $data): LenderAdvanceState
    {
        $fields = new Fields(LenderAdvanceState::class, $data);

        return new LenderAdvanceState(
            $fields->optionalId(LenderAdvanceId::class, 'advance'),
            $fields->optionalId(TransactionId::class, 'fact'),
            $fields->nestedMap('awaiting', $this->movements->fromArray(...)),
            $fields->nestedMap('settled', $this->movements->fromArray(...)),
            $fields->optionalMoney('claimed'),
            $fields->optionalMoney('commanded'),
            $fields->optionalInstant('moved_at'),
            $fields->optionalString('causation'),
            $fields->optionalEnum(AdvanceReturnKind::class, 'kind'),
            $fields->optionalMoney('undone'),
            $fields->optionalEndingReason('reason'),
        );
    }
}
