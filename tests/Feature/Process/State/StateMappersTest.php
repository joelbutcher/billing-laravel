<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process\State;

use JoelButcher\Billing\Contracts\Process\LenderAdvanceReturnState;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationState;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackState;
use JoelButcher\Billing\Contracts\Process\RefundCoordinationState;
use JoelButcher\Billing\Contracts\Process\SettlementReconciliationState;
use JoelButcher\Billing\Laravel\Exceptions\MalformedProcessState;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;
use JoelButcher\Billing\Laravel\Process\State\StateMappers;
use stdClass;

final class StateMappersTest extends MapperTestCase
{
    public function test_every_shipped_state_has_a_mapper(): void
    {
        $mappers = StateMappers::shipped();

        foreach ([
            OrderSettlementState::class,
            PaymentCollectionState::class,
            PaymentCompensationState::class,
            RefundCoordinationState::class,
            LenderAdvanceState::class,
            LenderAdvanceReturnState::class,
            PrepaymentChargebackState::class,
            SettlementReconciliationState::class,
        ] as $class) {
            self::assertSame($class, $mappers->for($class)->stateClass());
        }
    }

    public function test_a_state_with_no_mapper_is_refused(): void
    {
        $this->expectException(NoStateMapper::class);
        $this->expectExceptionMessage(stdClass::class);

        StateMappers::shipped()->for(stdClass::class);
    }

    public function test_a_mapper_given_another_class_of_state_refuses_it(): void
    {
        $this->expectException(NoStateMapper::class);
        $this->expectExceptionMessage(PaymentCollectionState::class);

        StateMappers::shipped()->for(OrderSettlementState::class)->toArray(PaymentCollectionState::fresh());
    }

    public function test_a_stored_movement_that_no_sequence_of_facts_could_produce_is_refused(): void
    {
        // Recorded allocation with no fact accounted for it: the saga never reaches this.
        $stored = self::stored(PaymentCollectionState::fresh());
        $stored['movement'] = [
            'order' => 'ord-1',
            'obligation' => ['order' => 'ord-1', 'line' => null],
            'expected' => ['amount' => '10.00', 'currency' => 'GBP'],
            'recorded' => ['amount' => '5.00', 'currency' => 'GBP'],
            'excess' => ['amount' => '0.00', 'currency' => 'GBP'],
            'accounted_by' => [],
        ];

        $this->expectException(MalformedProcessState::class);
        $this->expectExceptionMessage(PendingMovement::class);

        StateMappers::shipped()->fromArray(PaymentCollectionState::class, $stored);
    }
}
