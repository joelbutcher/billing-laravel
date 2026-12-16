<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process\State;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\PendingFunding;
use JoelButcher\Billing\Contracts\Process\SettlementPhase;
use JoelButcher\Billing\Contracts\Process\ShortfallClaim;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Laravel\Exceptions\MalformedProcessState;
use JoelButcher\Billing\Laravel\Process\State\StateMappers;
use Superscript\Monads\Option\Some;

final class OrderSettlementStateMapperTest extends MapperTestCase
{
    public function test_a_populated_state_survives_a_round_trip(): void
    {
        $state = self::populated();

        self::assertEquals($state, self::roundTrip($state));
    }

    public function test_an_empty_state_survives_a_round_trip(): void
    {
        $state = OrderSettlementState::fresh();

        self::assertEquals($state, self::roundTrip($state));
    }

    public function test_every_phase_is_stored_by_its_value_and_read_back(): void
    {
        foreach (SettlementPhase::cases() as $phase) {
            $populated = self::populated();
            $state = new OrderSettlementState(
                $phase,
                $populated->order,
                $populated->amountDue,
                $populated->deadline,
                $populated->balance,
                $populated->offered,
                $populated->applications,
                $populated->funders,
                $populated->collectedBy,
                $populated->awaiting,
                $populated->terminated,
                $populated->allocation,
                $populated->movements,
                $populated->drawOwed,
                $populated->shortfall,
                $populated->suspended,
                $populated->suspensionVersion,
                $populated->expiryHeld,
            );
            $stored = self::stored($state);

            self::assertSame($phase->value, $stored['phase']);
            self::assertEquals($state, self::roundTrip($state));
        }

        self::assertSame('paid', SettlementPhase::Paid->value);
        self::assertSame('expiring', SettlementPhase::Expiring->value);
    }

    public function test_keys_are_the_constructor_parameters_in_snake_case(): void
    {
        $stored = self::stored(self::populated());

        self::assertSame([
            'phase', 'order', 'amount_due', 'deadline', 'balance', 'offered', 'applications',
            'funders', 'collected_by', 'awaiting', 'terminated', 'allocation', 'movements', 'draw_owed',
            'shortfall', 'suspended', 'suspension_version', 'expiry_held',
        ], array_keys($stored));
        self::assertSame('awaiting_allocation', $stored['phase']);
        self::assertSame(['amount' => '100.00', 'currency' => 'GBP'], $stored['amount_due']);
        self::assertSame('ord-1', $stored['order']);
    }

    public function test_a_stored_state_missing_a_key_is_refused_naming_the_class_and_the_key(): void
    {
        $stored = self::stored(self::populated());
        unset($stored['draw_owed']);

        $this->expectException(MalformedProcessState::class);
        $this->expectExceptionMessage(OrderSettlementState::class);
        $this->expectExceptionMessage('draw_owed');

        StateMappers::shipped()->fromArray(OrderSettlementState::class, $stored);
    }

    public function test_a_stored_value_of_the_wrong_shape_is_refused(): void
    {
        $stored = self::stored(self::populated());
        $stored['amount_due'] = ['amount' => 'lots'];

        $this->expectException(MalformedProcessState::class);
        $this->expectExceptionMessage('amount_due');

        StateMappers::shipped()->fromArray(OrderSettlementState::class, $stored);
    }

    private static function populated(): OrderSettlementState
    {
        return new OrderSettlementState(
            SettlementPhase::AwaitingAllocation,
            new Some(OrderId::fromString('ord-1')),
            new Some(self::gbp('100.00')),
            new Some(DeadlineId::fromString('deadline-1')),
            new Some(CustomerBalanceId::fromString('balance-cus-1')),
            new Some(self::gbp('20.00')),
            ['evt-app-1', 'evt-app-2'],
            ['pay-1', 'pay-2'],
            ['pay-1|evt-cap-1'],
            [
                new PendingFunding(FundingSourceRef::capturedPayment('pay-1'), self::gbp('30.00')),
                new PendingFunding(FundingSourceRef::balanceApplication('evt-app-1'), self::gbp('20.00')),
            ],
            ['pay-2'],
            new Some(AllocationId::fromString('alloc-ord-1')),
            [
                'captured_payment:pay-1' => self::movement(),
                'balance_application:evt-app-1' => self::freshMovement(),
            ],
            true,
            new Some(new ShortfallClaim(
                CustomerBalanceId::fromString('balance-cus-1'),
                self::gbp('50.00'),
                true,
                self::gbp('12.00'),
                true,
                self::gbp('10.00'),
                true,
                true,
            )),
            true,
            3,
            true,
        );
    }
}
