<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing\Repositories;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementAggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementRepository;
use JoelButcher\Billing\Infra\Ledger\AgencyPlacement;

/**
 * Stores agency placement streams in the billing event store. Resolve it as AgencyPlacementRepository.
 *
 * @extends EventSourcedAggregateRootRepository<AgencyPlacementAggregateRoot>
 */
final class EventStoreAgencyPlacementRepository extends EventSourcedAggregateRootRepository implements AgencyPlacementRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(AgencyPlacement::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
