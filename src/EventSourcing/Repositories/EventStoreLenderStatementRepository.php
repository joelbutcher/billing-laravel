<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing\Repositories;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Financing\LenderStatementAggregateRoot;
use JoelButcher\Billing\Contracts\Financing\LenderStatementRepository;
use JoelButcher\Billing\Infra\Financing\LenderStatement;

/**
 * Stores lender statement streams in the billing event store. Resolve it as LenderStatementRepository.
 *
 * @extends EventSourcedAggregateRootRepository<LenderStatementAggregateRoot>
 */
final class EventStoreLenderStatementRepository extends EventSourcedAggregateRootRepository implements LenderStatementRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(LenderStatement::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
