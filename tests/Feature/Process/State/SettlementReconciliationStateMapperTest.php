<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process\State;

use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\OpenedSettlementReport;
use JoelButcher\Billing\Contracts\Process\SettlementReconciliationState;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use Superscript\Monads\Option\Some;

final class SettlementReconciliationStateMapperTest extends MapperTestCase
{
    public function test_a_populated_state_survives_a_round_trip(): void
    {
        $state = new SettlementReconciliationState(
            new Some(new OpenedSettlementReport(SettlementId::fromString('settle-1'), self::at(30, 250))),
            [EventId::fromString('evt-d1'), EventId::fromString('evt-d2')],
        );

        self::assertEquals($state, self::roundTrip($state));
    }

    public function test_an_empty_state_survives_a_round_trip(): void
    {
        $state = SettlementReconciliationState::fresh();

        self::assertEquals($state, self::roundTrip($state));
    }
}
