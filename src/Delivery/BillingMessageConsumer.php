<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\UndeliverableMessage;
use JoelButcher\Billing\Laravel\Process\ProcessRunner;
use JoelButcher\Billing\Laravel\Projections\ProjectionRunner;
use Psl\Vec;

/**
 * Delivers one relayed message to everything that reads the event stream, in a fixed order:
 * the projections, then each reactor, then the sagas.
 *
 * Projections go first, so a saga's facts and a reactor's lookups see the message they are
 * handling. Everything runs inside the message's own tenant and correlation, read from its
 * headers, and the worker's previous context is restored afterwards. A long-lived worker relaying
 * two runs back to back therefore stamps each run's tenant on whatever its message causes.
 *
 * Reactors are EventSauce MessageConsumers tagged `billing.reactors`. Like projections
 * they see every message at least once, so each must tolerate redelivery.
 */
final readonly class BillingMessageConsumer implements MessageConsumer
{
    /** @var list<MessageConsumer> */
    private array $reactors;

    public function __construct(
        private ProjectionRunner $projections,
        private ProcessRunner $processes,
        private TenantContext $tenants,
        private CorrelationContext $correlations,
        MessageConsumer ...$reactors,
    ) {
        $this->reactors = Vec\values($reactors);
    }

    /**
     * @throws UndeliverableMessage when the message has no tenant or no correlation
     */
    public function handle(Message $message): void
    {
        $tenant = TenantId::fromString(self::header($message, MessageHeaders::TENANT_ID));
        $correlation = CorrelationId::fromString(self::header($message, MessageHeaders::CORRELATION_ID));

        $this->tenants->within($tenant, fn () => $this->correlations->within($correlation, function () use ($message): void {
            $this->projections->project($message);

            foreach ($this->reactors as $reactor) {
                $reactor->handle($message);
            }

            $this->processes->handle($message);
        }));
    }

    /**
     * @return non-empty-string
     */
    private static function header(Message $message, string $name): string
    {
        $value = $message->header($name);

        return is_string($value) && $value !== ''
            ? $value
            : throw UndeliverableMessage::missingHeader($name, $message->payload()::class);
    }
}
