<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing\Repositories;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Ledger\LedgerAggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\LedgerRepository;
use JoelButcher\Billing\Infra\Ledger\Ledger;

/**
 * Stores ledger streams in the billing event store. Resolve it as LedgerRepository.
 *
 * @extends EventSourcedAggregateRootRepository<LedgerAggregateRoot>
 */
final class EventStoreLedgerRepository extends EventSourcedAggregateRootRepository implements LedgerRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(Ledger::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
