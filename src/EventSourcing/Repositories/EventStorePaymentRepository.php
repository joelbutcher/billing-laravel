<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing\Repositories;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Payments\PaymentAggregateRoot;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
use JoelButcher\Billing\Infra\Payments\Payment;

/**
 * Stores payment streams in the billing event store. Resolve it as PaymentRepository.
 *
 * @extends EventSourcedAggregateRootRepository<PaymentAggregateRoot>
 */
final class EventStorePaymentRepository extends EventSourcedAggregateRootRepository implements PaymentRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(Payment::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
