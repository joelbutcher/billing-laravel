<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process\State;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionPhase;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use Superscript\Monads\Option\Some;

final class PaymentCollectionStateMapperTest extends MapperTestCase
{
    public function test_a_populated_state_survives_a_round_trip(): void
    {
        $state = new PaymentCollectionState(
            PaymentCollectionPhase::Settling,
            new Some(PaymentId::fromString('pay-1')),
            new Some(OrderId::fromString('ord-1')),
            new Some(self::gbp('60.00')),
            new Some(self::ref('authorization', 'auth_1')),
            new Some(DeadlineId::fromString('deadline-1')),
            new Some(AllocationId::fromString('alloc-ord-1')),
            new Some(self::movement()),
            new Some(self::gbp('40.00')),
            ['evt-cap-1', 'evt-cap-2'],
        );

        self::assertEquals($state, self::roundTrip($state));
    }

    public function test_an_empty_state_survives_a_round_trip(): void
    {
        $state = PaymentCollectionState::fresh();

        self::assertEquals($state, self::roundTrip($state));
    }
}
