<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Testing;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use EventSauce\MessageOutbox\OutboxRepository;

/**
 * Hands every message it is given back to the outbox.
 */
final readonly class RequeuingConsumer implements MessageConsumer
{
    public function __construct(private OutboxRepository $outbox) {}

    public function handle(Message $message): void
    {
        $this->outbox->persist($message);
    }
}
