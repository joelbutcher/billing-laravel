<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing\Repositories;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Settlement\SettlementAggregateRoot;
use JoelButcher\Billing\Contracts\Settlement\SettlementRepository;
use JoelButcher\Billing\Infra\Settlement\Settlement;

/**
 * Stores settlement streams in the billing event store. Resolve it as SettlementRepository.
 *
 * @extends EventSourcedAggregateRootRepository<SettlementAggregateRoot>
 */
final class EventStoreSettlementRepository extends EventSourcedAggregateRootRepository implements SettlementRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(Settlement::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
