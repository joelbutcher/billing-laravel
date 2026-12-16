<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process\State;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationPhase;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationState;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use Superscript\Monads\Option\Some;

final class PaymentCompensationStateMapperTest extends MapperTestCase
{
    public function test_a_populated_state_survives_a_round_trip(): void
    {
        $state = new PaymentCompensationState(
            PaymentCompensationPhase::Restoring,
            new Some(PaymentId::fromString('pay-1')),
            new Some(OrderId::fromString('ord-1')),
            new Some(self::gbp('100.00')),
            new Some(self::gbp('80.00')),
            new Some(self::at(10, 500)),
            new Some(DeadlineId::fromString('deadline-1')),
            new Some(AllocationId::fromString('alloc-ord-1')),
            new Some(self::movement()),
            new Some('evt-resolution-1'),
            [EventId::fromString('evt-a'), EventId::fromString('evt-b')],
            new Some('cause-1'),
            new Some(DisputeOutcome::Won),
        );

        self::assertEquals($state, self::roundTrip($state));
    }

    public function test_an_empty_state_survives_a_round_trip(): void
    {
        $state = PaymentCompensationState::fresh();

        self::assertEquals($state, self::roundTrip($state));
    }
}
