<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Core\Allocation\Command\OpenAllocation;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Projections\Messages;

/**
 * Opens an order's allocation when the order is placed with something to pay.
 *
 * No saga opens an allocation, and the allocation is what makes an order paid. The allocation's id
 * is `alloc-{orderId}`, so the obligation projection can find it and answer the settlement saga
 * with it. An order placed with nothing to pay gets no allocation: one cannot be opened for zero.
 */
final readonly class OpenAllocations implements Reactor
{
    public function __construct(private CommandBus $commands) {}

    public static function allocationFor(OrderId $order): AllocationId
    {
        return AllocationId::fromString('alloc-'.$order->toString());
    }

    public function name(): string
    {
        return 'open-allocations';
    }

    public function handles(): array
    {
        return [OrderPlaced::class];
    }

    public function react(Message $message): void
    {
        $placed = $message->payload();

        if (! $placed instanceof OrderPlaced || ! $placed->totals->amountDue->isPositive()) {
            return;
        }

        $order = OrderId::fromString(Messages::stream($message));
        $allocation = self::allocationFor($order);

        $this->commands->dispatch(AddressedCommand::of(
            $allocation,
            new OpenAllocation($allocation, $order, $placed->totals->amountDue),
        ));
    }
}
