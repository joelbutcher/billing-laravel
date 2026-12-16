<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;

/**
 * Stamps the current correlation as the `correlation_id` header on every message that does not
 * already carry one. Every saga routes on that header.
 */
final readonly class CorrelationDecorator implements MessageDecorator
{
    public function __construct(
        private CorrelationContext $context,
    ) {}

    public function decorate(Message $message): Message
    {
        if ($message->header(MessageHeaders::CORRELATION_ID) !== null) {
            return $message;
        }

        return $message->withHeader(MessageHeaders::CORRELATION_ID, $this->context->current()->toString());
    }
}
