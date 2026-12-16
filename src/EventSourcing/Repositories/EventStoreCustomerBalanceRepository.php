<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing\Repositories;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceAggregateRoot;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceRepository;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;

/**
 * Stores customer balance streams in the billing event store. Resolve it as CustomerBalanceRepository.
 *
 * @extends EventSourcedAggregateRootRepository<CustomerBalanceAggregateRoot>
 */
final class EventStoreCustomerBalanceRepository extends EventSourcedAggregateRootRepository implements CustomerBalanceRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(CustomerBalance::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
