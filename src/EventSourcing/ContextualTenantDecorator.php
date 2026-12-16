<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use JoelButcher\Billing\Infra\Shared\TenantMessageDecorator;
use JoelButcher\Billing\Laravel\Context\TenantContext;

/**
 * Stamps each message with the tenant current at the moment it is recorded.
 *
 * The decorator chain is a singleton, but the tenant changes from one unit of work to the next, so
 * this builds the core's TenantMessageDecorator for every message. Its check still runs: a message
 * that already carries a different tenant is refused.
 */
final readonly class ContextualTenantDecorator implements MessageDecorator
{
    public function __construct(
        private TenantContext $context,
    ) {}

    public function decorate(Message $message): Message
    {
        return new TenantMessageDecorator($this->context->current())->decorate($message);
    }
}
