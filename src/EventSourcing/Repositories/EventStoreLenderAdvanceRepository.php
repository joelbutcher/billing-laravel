<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing\Repositories;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceAggregateRoot;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceRepository;
use JoelButcher\Billing\Infra\Financing\LenderAdvance;

/**
 * Stores lender advance streams in the billing event store. Resolve it as LenderAdvanceRepository.
 *
 * @extends EventSourcedAggregateRootRepository<LenderAdvanceAggregateRoot>
 */
final class EventStoreLenderAdvanceRepository extends EventSourcedAggregateRootRepository implements LenderAdvanceRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(LenderAdvance::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
