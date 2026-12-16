<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing\Repositories;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsAggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsRepository;
use JoelButcher\Billing\Infra\Ledger\PrincipalTerms;

/**
 * Stores principal terms streams in the billing event store. Resolve it as PrincipalTermsRepository.
 *
 * @extends EventSourcedAggregateRootRepository<PrincipalTermsAggregateRoot>
 */
final class EventStorePrincipalTermsRepository extends EventSourcedAggregateRootRepository implements PrincipalTermsRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(PrincipalTerms::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
