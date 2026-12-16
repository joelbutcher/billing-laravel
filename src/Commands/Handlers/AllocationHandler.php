<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands\Handlers;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\AllocationRepository;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFundingAcrossLines;
use JoelButcher\Billing\Core\Allocation\Command\CloseAllocation;
use JoelButcher\Billing\Core\Allocation\Command\OpenAllocation;
use JoelButcher\Billing\Core\Allocation\Command\ReverseAllocation;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Laravel\Commands\Addressing;
use JoelButcher\Billing\Laravel\Commands\CommandHandler;
use JoelButcher\Billing\Laravel\Exceptions\UnhandledCommand;

/**
 * Applies the Allocation commands to allocation streams. `OpenAllocation` creates the stream; the
 * others retrieve it, allocate, reverse or close, and persist the result.
 *
 * Every Allocation command names its own stream, and the handler refuses one addressed elsewhere.
 */
final readonly class AllocationHandler implements CommandHandler
{
    public function __construct(private AllocationRepository $allocations) {}

    public function target(): string
    {
        return AllocationId::class;
    }

    public function handles(): array
    {
        return [
            OpenAllocation::class,
            AllocateFunding::class,
            AllocateFundingAcrossLines::class,
            ReverseAllocation::class,
            CloseAllocation::class,
        ];
    }

    public function handle(AggregateRootId $target, object $command, ?string $effectKey = null): void
    {
        if ($command instanceof OpenAllocation) {
            Addressing::assertSame($target, $command->allocationId, $command);
            $this->allocations->persist(Allocation::open(
                $command->allocationId,
                $command->order,
                $command->obligationTotal,
                ...$command->lineCaps,
            ));

            return;
        }

        if (
            ! $command instanceof AllocateFunding
            && ! $command instanceof AllocateFundingAcrossLines
            && ! $command instanceof ReverseAllocation
            && ! $command instanceof CloseAllocation
        ) {
            throw UnhandledCommand::for($command::class, $target::class);
        }

        Addressing::assertSame($target, $command->allocationId, $command);
        $allocation = $this->allocations->retrieve($target);

        match (true) {
            $command instanceof AllocateFunding => $allocation->allocate($command->source, $command->offered, $command->capacity),
            $command instanceof AllocateFundingAcrossLines => $allocation->allocateAcrossLines($command->source, $command->offered, $command->capacity, ...$command->lines),
            $command instanceof ReverseAllocation => $allocation->reverse($command->source, $command->obligation, $command->amount),
            $command instanceof CloseAllocation => $allocation->close(),
        };

        $this->allocations->persist($allocation);
    }
}
