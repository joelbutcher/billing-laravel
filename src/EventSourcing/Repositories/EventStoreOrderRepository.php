<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing\Repositories;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Ordering\OrderAggregateRoot;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Infra\Ordering\Order;

/**
 * Stores order streams in the billing event store. Resolve it as OrderRepository.
 *
 * @extends EventSourcedAggregateRootRepository<OrderAggregateRoot>
 */
final class EventStoreOrderRepository extends EventSourcedAggregateRootRepository implements OrderRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(Order::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
