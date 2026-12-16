<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process\State;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackPhase;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackState;
use JoelButcher\Billing\Contracts\Process\QueuedTopUpClaim;
use Superscript\Monads\Option\Some;

final class PrepaymentChargebackStateMapperTest extends MapperTestCase
{
    public function test_a_populated_state_survives_a_round_trip(): void
    {
        $state = new PrepaymentChargebackState(
            PrepaymentChargebackPhase::Recovering,
            new Some(PaymentId::fromString('pay-1')),
            new Some(CustomerBalanceId::fromString('balance-cus-1')),
            new Some(self::gbp('50.00')),
            new Some('evt-dispute-1'),
            new Some('evt-resolution-1'),
            new Some(DisputeOutcome::Won),
            [EventId::fromString('evt-a'), EventId::fromString('evt-b')],
            [
                new QueuedTopUpClaim(self::gbp('20.00'), 'evt-dispute-2', new Some('evt-resolution-2'), new Some(DisputeOutcome::Lost)),
                new QueuedTopUpClaim(self::gbp('5.00'), 'evt-dispute-3'),
            ],
        );

        self::assertEquals($state, self::roundTrip($state));
    }

    public function test_an_empty_state_survives_a_round_trip(): void
    {
        $state = PrepaymentChargebackState::fresh();

        self::assertEquals($state, self::roundTrip($state));
    }
}
