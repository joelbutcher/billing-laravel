<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process\State;

use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceReturnState;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use Superscript\Monads\Option\Some;

final class LenderAdvanceReturnStateMapperTest extends MapperTestCase
{
    public function test_a_populated_state_survives_a_round_trip(): void
    {
        $state = new LenderAdvanceReturnState(
            new Some(LenderAdvanceId::fromString('advance-1')),
            ['alloc-ord-2' => self::gbp('40.00'), 'alloc-ord-1' => self::gbp('0.00')],
            [
                new LenderAdvanceState(
                    new Some(LenderAdvanceId::fromString('advance-1')),
                    new Some(TransactionId::fromString('txn-1')),
                    ['alloc-ord-1' => self::movement()],
                    ['alloc-ord-2' => self::movement('ord-2', 'two')],
                    new Some(self::gbp('100.00')),
                    new Some(self::gbp('90.00')),
                    new Some(self::at(3, 250)),
                    new Some('cause-1'),
                    new Some(AdvanceReturnKind::RefundToLender),
                    new Some(self::gbp('60.00')),
                    new Some(EndingReason::fromString('moved_home')),
                ),
                LenderAdvanceState::fresh(),
            ],
            ['txn-1', 'txn-2'],
        );

        self::assertEquals($state, self::roundTrip($state));
    }

    public function test_an_empty_state_survives_a_round_trip(): void
    {
        $state = LenderAdvanceReturnState::fresh();

        self::assertEquals($state, self::roundTrip($state));
    }
}
