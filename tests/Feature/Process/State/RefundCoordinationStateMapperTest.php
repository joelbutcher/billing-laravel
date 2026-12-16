<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process\State;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\PendingRefund;
use JoelButcher\Billing\Contracts\Process\RefundCoordinationState;
use JoelButcher\Billing\Contracts\Process\RefundOutcome;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use Superscript\Monads\Option\Some;

final class RefundCoordinationStateMapperTest extends MapperTestCase
{
    public function test_a_populated_state_survives_a_round_trip(): void
    {
        $state = new RefundCoordinationState(
            new Some(PaymentId::fromString('pay-1')),
            new Some(OrderId::fromString('ord-1')),
            [
                // Two refunds in the order they were raised; the store must not reorder them.
                'refund-2' => new PendingRefund(
                    RefundId::fromString('refund-2'),
                    RefundOutcome::Reversing,
                    self::gbp('30.00'),
                    new Some(DeadlineId::fromString('deadline-2')),
                    new Some(AllocationId::fromString('alloc-ord-1')),
                    new Some(self::movement(prefix: 'rev')),
                    new Some(self::gbp('30.00')),
                    new Some(self::at(5)),
                    new Some('cause-2'),
                    new Some(self::at(9)),
                    new Some(self::movement(prefix: 'restore')),
                ),
                'refund-1' => PendingRefund::of(RefundId::fromString('refund-1'), self::gbp('10.00')),
            ],
            [EventId::fromString('evt-r1'), EventId::fromString('evt-r2')],
        );

        $restored = self::roundTrip($state);

        self::assertEquals($state, $restored);
        self::assertInstanceOf(RefundCoordinationState::class, $restored);
        self::assertSame(['refund-2', 'refund-1'], array_keys($restored->refunds));
    }

    public function test_an_empty_state_survives_a_round_trip(): void
    {
        $state = RefundCoordinationState::fresh();

        self::assertEquals($state, self::roundTrip($state));
    }
}
