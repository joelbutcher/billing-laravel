<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Laravel\Exceptions\MalformedProcessState;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;
use Psl\Iter;

/**
 * Stores a PendingMovement: an offer to one obligation and what allocation has said about it.
 *
 * A movement is only ever built by the saga folding facts into it, so it is rebuilt the same way:
 * the stored expectation, then the stored recorded and excess totals folded in against the stored
 * fact ids, in their stored order. That yields a value equal to the one saved, because a movement
 * keeps only the totals and the ids, never which fact contributed what.
 *
 * A stored movement no fold could have produced is refused: totals with no fact behind them, both a
 * recorded and an excess total from a single fact, a repeated fact id, or a total in another
 * currency.
 */
final readonly class PendingMovementMapper implements StateMapper
{
    public function stateClass(): string
    {
        return PendingMovement::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof PendingMovement) {
            throw NoStateMapper::mismatch(PendingMovement::class, $state::class);
        }

        return [
            'order' => Values::id($state->order),
            'obligation' => Values::obligation($state->obligation),
            'expected' => Values::money($state->expected),
            'recorded' => Values::money($state->recorded),
            'excess' => Values::money($state->excess),
            'accounted_by' => Values::ids($state->accountedBy),
        ];
    }

    public function fromArray(array $data): PendingMovement
    {
        $fields = new Fields(PendingMovement::class, $data);

        $order = $fields->id(OrderId::class, 'order');
        $obligation = $fields->obligation('obligation');
        $expected = $fields->money('expected');
        $recorded = $fields->money('recorded');
        $excess = $fields->money('excess');
        $facts = $fields->ids(EventId::class, 'accounted_by');

        self::assertSameCurrency($expected, $recorded, 'recorded');
        self::assertSameCurrency($expected, $excess, 'excess');

        $movement = PendingMovement::of($order, $obligation, $expected);
        $zero = Money::zero($expected->getCurrency());
        $spillsFirst = $recorded->isZero() && ! $excess->isZero();
        $spillsSecond = ! $recorded->isZero() && ! $excess->isZero();

        foreach ($facts as $index => $fact) {
            $movement = match (true) {
                $index === 0 && $spillsFirst => $movement->spill($fact, $excess),
                $index === 0 => $movement->record($fact, $obligation, $recorded),
                $index === 1 && $spillsSecond => $movement->spill($fact, $excess),
                default => $movement->record($fact, $obligation, $zero),
            };
        }

        if (! $movement->recorded->isEqualTo($recorded) || ! $movement->excess->isEqualTo($excess)) {
            throw MalformedProcessState::unreachable(PendingMovement::class, 'its recorded and excess totals need more facts than it has accounted for.');
        }

        if (Iter\count($movement->accountedBy) !== Iter\count($facts)) {
            throw MalformedProcessState::unreachable(PendingMovement::class, 'its accounted facts repeat an id.');
        }

        return $movement;
    }

    private static function assertSameCurrency(Money $expected, Money $total, string $key): void
    {
        if ($total->getCurrency()->getCurrencyCode() !== $expected->getCurrency()->getCurrencyCode()) {
            throw MalformedProcessState::invalidValue(PendingMovement::class, $key, 'expected the currency of `expected`.');
        }
    }
}
