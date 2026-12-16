<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

/**
 * Finds the mapper for a saga's state by the state's class, and stores or rebuilds state through it.
 *
 * `shipped()` holds a mapper for the state of every saga the core ships. The process store saves
 * `toArray($process->state())` beside the saga's ProcessType and rebuilds with
 * `fromArray($stateClass, $row)`.
 */
final readonly class StateMappers
{
    /** @var array<class-string, StateMapper> */
    private array $mappers;

    public function __construct(StateMapper ...$mappers)
    {
        $byClass = [];

        foreach ($mappers as $mapper) {
            $byClass[$mapper->stateClass()] = $mapper;
        }

        $this->mappers = $byClass;
    }

    public static function shipped(): self
    {
        return new self(
            new OrderSettlementStateMapper,
            new PaymentCollectionStateMapper,
            new PaymentCompensationStateMapper,
            new RefundCoordinationStateMapper,
            new LenderAdvanceStateMapper,
            new LenderAdvanceReturnStateMapper,
            new SettlementReconciliationStateMapper,
            new PrepaymentChargebackStateMapper,
        );
    }

    /**
     * @param  class-string  $stateClass
     */
    public function for(string $stateClass): StateMapper
    {
        return $this->mappers[$stateClass] ?? throw NoStateMapper::for($stateClass);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $state): array
    {
        return $this->for($state::class)->toArray($state);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $stateClass
     * @param  array<array-key, mixed>  $data
     * @return T
     */
    public function fromArray(string $stateClass, array $data): object
    {
        $state = $this->for($stateClass)->fromArray($data);

        if (! $state instanceof $stateClass) {
            throw NoStateMapper::for($stateClass);
        }

        return $state;
    }
}
