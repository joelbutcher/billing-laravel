<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Ports\OrderCorrelations;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use LogicException;

/**
 * Reads an order with what it has been funded and refunded, which the core's Order answers and its
 * repository's contract does not, and sends commands to it inside its own workflow.
 *
 * A lender's advance may pay for orders from several workflows, and is handled in its own. The saga
 * settling each order listens only in that order's workflow, so a mark recorded anywhere else would
 * leave it believing the order is still unpaid.
 *
 * @internal
 */
final readonly class OrderStreams
{
    public function __construct(
        private OrderRepository $orders,
        private OrderCorrelations $workflows,
        private CorrelationContext $correlations,
        private CommandBus $commands,
    ) {}

    public function send(OrderId $order, object $command): void
    {
        $dispatch = fn () => $this->commands->dispatch(AddressedCommand::of($order, $command));

        $this->workflows->correlationOf($order)->mapOrElse(
            $dispatch,
            fn (CorrelationId $workflow) => $this->correlations->within($workflow, $dispatch),
        );
    }

    public function retrieve(OrderId $id): Order
    {
        $order = $this->orders->retrieve($id);

        return $order instanceof Order
            ? $order
            : throw new LogicException('Paid and refunded state need the bound '.OrderRepository::class.' to return '.Order::class.', not '.$order::class.'.');
    }
}
