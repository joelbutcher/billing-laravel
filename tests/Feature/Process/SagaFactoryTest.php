<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process;

use Brick\DateTime\Duration;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Process\SettlementReconciliationState;
use JoelButcher\Billing\Core\Process\AuthCaptureProcess;
use JoelButcher\Billing\Core\Process\ChargebackProcess;
use JoelButcher\Billing\Core\Process\DirectDebitCollectionProcess;
use JoelButcher\Billing\Core\Process\LenderAdvanceProcess;
use JoelButcher\Billing\Core\Process\LenderAdvanceReturnProcess;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Core\Process\PrepaymentChargebackProcess;
use JoelButcher\Billing\Core\Process\RefundProcess;
use JoelButcher\Billing\Core\Process\SettlementReconciliationProcess;
use JoelButcher\Billing\Laravel\Exceptions\MismatchedSagaState;
use JoelButcher\Billing\Laravel\Exceptions\UnregisteredSaga;
use JoelButcher\Billing\Laravel\Process\SagaFactory;
use JoelButcher\Billing\Laravel\Process\State\StateMappers;
use JoelButcher\Billing\Laravel\Tests\TestCase;
use ReflectionProperty;

final class SagaFactoryTest extends TestCase
{
    public function test_every_shipped_saga_is_registered(): void
    {
        $expected = [
            OrderSettlementProcess::class,
            AuthCaptureProcess::class,
            DirectDebitCollectionProcess::class,
            ChargebackProcess::class,
            RefundProcess::class,
            LenderAdvanceProcess::class,
            LenderAdvanceReturnProcess::class,
            PrepaymentChargebackProcess::class,
            SettlementReconciliationProcess::class,
        ];

        $classes = $this->resolve(SagaFactory::class)->classes();

        self::assertSame([], array_diff($expected, $classes));
        self::assertCount(9, $classes);
    }

    public function test_windows_come_from_config(): void
    {
        $this->application()['config']->set('billing.windows.payment', 3);
        $this->application()['config']->set('billing.windows.chargeback_evidence', 21);
        $this->application()->forgetInstance(SagaFactory::class);

        $sagas = $this->resolve(SagaFactory::class);

        self::assertEquals(Duration::ofDays(3), self::window($sagas->fresh(OrderSettlementProcess::type()), 'paymentWindow'));
        self::assertEquals(Duration::ofDays(21), self::window($sagas->fresh(ChargebackProcess::type()), 'evidenceWindow'));
    }

    public function test_every_registered_saga_s_state_has_a_mapper(): void
    {
        $sagas = $this->resolve(SagaFactory::class);
        $mappers = $this->resolve(StateMappers::class);

        foreach ($sagas->classes() as $class) {
            $state = $sagas->fresh($class::type())->state();

            self::assertSame($state::class, $mappers->for($state::class)->stateClass(), $class);
        }
    }

    public function test_every_saga_the_core_ships_is_registered(): void
    {
        $types = array_map(static fn (string $class): string => $class::type()->value, $this->resolve(SagaFactory::class)->classes());

        self::assertEqualsCanonicalizing([
            'order_settlement',
            'auth_capture',
            'direct_debit_collection',
            'chargeback',
            'refund_coordination',
            'lender_advance',
            'lender_advance_return',
            'prepayment_chargeback',
            'settlement_reconciliation',
        ], $types);
    }

    public function test_an_unregistered_type_is_refused_by_name(): void
    {
        $this->expectException(UnregisteredSaga::class);
        $this->expectExceptionMessage('"send_keys"');

        $this->resolve(SagaFactory::class)->fresh(ProcessType::fromString('send_keys'));
    }

    public function test_a_saga_is_not_rebuilt_around_another_saga_s_state(): void
    {
        $this->expectException(MismatchedSagaState::class);
        $this->expectExceptionMessage(OrderSettlementProcess::class);

        $this->resolve(SagaFactory::class)->restore(OrderSettlementProcess::type(), SettlementReconciliationState::fresh());
    }

    private static function window(object $saga, string $property): mixed
    {
        return new ReflectionProperty($saga, $property)->getValue($saga);
    }
}
