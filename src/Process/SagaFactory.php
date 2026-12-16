<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process;

use Brick\DateTime\Duration;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceReturnState;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationState;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackState;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Process\RefundCoordinationState;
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
use Psl\Vec;

/**
 * The one place that knows how to build every saga the application runs, keyed by ProcessType.
 *
 * The runner builds a saga fresh for a starting message, and the process store rebuilds one around
 * its saved state. Both go through this factory, so each saga's window is set once. It is also the
 * saga registry: a saga left out of it never advances, and nothing reports the omission.
 *
 * `shipped()` registers the nine sagas the core ships with the windows in
 * `billing.windows`. Add your own with `with()`:
 *
 * ```php
 * $this->app->extend(SagaFactory::class, fn (SagaFactory $sagas) => $sagas->with(
 *     new SagaDefinition(SendKeysProcess::class, fn (?object $s) => new SendKeysProcess($s)),
 * ));
 * ```
 */
final readonly class SagaFactory
{
    /** @var array<string, SagaDefinition> keyed by ProcessType value */
    private array $definitions;

    public function __construct(SagaDefinition ...$definitions)
    {
        $keyed = [];

        foreach ($definitions as $definition) {
            $keyed[$definition->class::type()->value] = $definition;
        }

        $this->definitions = $keyed;
    }

    /**
     * The nine shipped sagas, each windowed saga given its window in days.
     *
     * @param  array{payment: int, authorization: int, direct_debit_confirmation: int, chargeback_evidence: int, refund_gateway: int}  $windows
     */
    public static function shipped(array $windows): self
    {
        $days = static fn (int $days): Duration => Duration::ofDays($days);
        $payment = $days($windows['payment']);
        $authorization = $days($windows['authorization']);
        $confirmation = $days($windows['direct_debit_confirmation']);
        $evidence = $days($windows['chargeback_evidence']);
        $refund = $days($windows['refund_gateway']);

        return new self(
            new SagaDefinition(
                OrderSettlementProcess::class,
                static fn (?object $state): ProcessManager => new OrderSettlementProcess(
                    $payment,
                    self::stateOf($state, OrderSettlementState::class, OrderSettlementProcess::class),
                ),
            ),
            new SagaDefinition(
                AuthCaptureProcess::class,
                static fn (?object $state): ProcessManager => new AuthCaptureProcess(
                    $authorization,
                    self::stateOf($state, PaymentCollectionState::class, AuthCaptureProcess::class),
                ),
            ),
            new SagaDefinition(
                DirectDebitCollectionProcess::class,
                static fn (?object $state): ProcessManager => new DirectDebitCollectionProcess(
                    $confirmation,
                    self::stateOf($state, PaymentCollectionState::class, DirectDebitCollectionProcess::class),
                ),
            ),
            new SagaDefinition(
                ChargebackProcess::class,
                static fn (?object $state): ProcessManager => new ChargebackProcess(
                    $evidence,
                    self::stateOf($state, PaymentCompensationState::class, ChargebackProcess::class),
                ),
            ),
            new SagaDefinition(
                RefundProcess::class,
                static fn (?object $state): ProcessManager => new RefundProcess(
                    $refund,
                    self::stateOf($state, RefundCoordinationState::class, RefundProcess::class),
                ),
            ),
            new SagaDefinition(
                LenderAdvanceProcess::class,
                static fn (?object $state): ProcessManager => new LenderAdvanceProcess(
                    self::stateOf($state, LenderAdvanceState::class, LenderAdvanceProcess::class),
                ),
            ),
            new SagaDefinition(
                LenderAdvanceReturnProcess::class,
                static fn (?object $state): ProcessManager => new LenderAdvanceReturnProcess(
                    self::stateOf($state, LenderAdvanceReturnState::class, LenderAdvanceReturnProcess::class),
                ),
            ),
            new SagaDefinition(
                PrepaymentChargebackProcess::class,
                static fn (?object $state): ProcessManager => new PrepaymentChargebackProcess(
                    self::stateOf($state, PrepaymentChargebackState::class, PrepaymentChargebackProcess::class),
                ),
            ),
            new SagaDefinition(
                SettlementReconciliationProcess::class,
                static fn (?object $state): ProcessManager => new SettlementReconciliationProcess(
                    self::stateOf($state, SettlementReconciliationState::class, SettlementReconciliationProcess::class),
                ),
            ),
        );
    }

    /**
     * The same factory with more sagas registered. A definition whose ProcessType is already
     * registered replaces it.
     */
    public function with(SagaDefinition ...$definitions): self
    {
        return new self(...Vec\values($this->definitions), ...$definitions);
    }

    /**
     * @return list<class-string<ProcessManager>>
     */
    public function classes(): array
    {
        return Vec\map($this->definitions, static fn (SagaDefinition $definition): string => $definition->class);
    }

    /**
     * @throws UnregisteredSaga
     */
    public function fresh(ProcessType $type): ProcessManager
    {
        return ($this->definition($type)->build)(null);
    }

    /**
     * @throws UnregisteredSaga
     * @throws MismatchedSagaState when the state is not the class the saga keeps
     */
    public function restore(ProcessType $type, object $state): ProcessManager
    {
        return ($this->definition($type)->build)($state);
    }

    /**
     * The class of state a saga of this type keeps, read from a fresh instance.
     *
     * @return class-string
     *
     * @throws UnregisteredSaga
     */
    public function stateClass(ProcessType $type): string
    {
        return $this->fresh($type)->state()::class;
    }

    private function definition(ProcessType $type): SagaDefinition
    {
        return $this->definitions[$type->value] ?? throw UnregisteredSaga::forType($type->value);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    private static function stateOf(?object $state, string $class, string $saga): ?object
    {
        if ($state === null || $state instanceof $class) {
            return $state;
        }

        throw MismatchedSagaState::for($saga, $class, $state::class);
    }
}
