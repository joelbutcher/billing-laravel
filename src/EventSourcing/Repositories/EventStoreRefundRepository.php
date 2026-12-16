<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing\Repositories;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Refunds\RefundAggregateRoot;
use JoelButcher\Billing\Contracts\Refunds\RefundRepository;
use JoelButcher\Billing\Infra\Refunds\Refund;

/**
 * Stores refund streams in the billing event store. Resolve it as RefundRepository.
 *
 * @extends EventSourcedAggregateRootRepository<RefundAggregateRoot>
 */
final class EventStoreRefundRepository extends EventSourcedAggregateRootRepository implements RefundRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(Refund::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
