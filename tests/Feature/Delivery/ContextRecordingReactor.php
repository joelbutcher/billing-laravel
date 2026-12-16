<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use Closure;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;

/**
 * Records the tenant and correlation each relayed message is handled under.
 */
final readonly class ContextRecordingReactor implements MessageConsumer
{
    /**
     * @param  Closure(array{header: mixed, tenant: string, correlation: string, correlationHeader: mixed}): void  $record
     */
    public function __construct(
        private TenantContext $tenants,
        private CorrelationContext $correlations,
        private Closure $record,
    ) {}

    public function handle(Message $message): void
    {
        ($this->record)([
            'header' => $message->header(MessageHeaders::TENANT_ID),
            'tenant' => $this->tenants->current()->toString(),
            'correlation' => $this->correlations->current()->toString(),
            'correlationHeader' => $message->header(MessageHeaders::CORRELATION_ID),
        ]);
    }
}
