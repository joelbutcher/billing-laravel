<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use Illuminate\Database\ConnectionInterface;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\UnprojectableMessage;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\ProjectionRunner;
use Psl\Iter;

/**
 * Hands each message to one reactor, exactly once.
 *
 * Delivery is at least once, so the runner claims the message in `billing_projected_messages`,
 * keyed by `reactor:{name}` and the event id, in the same transaction as whatever the reactor
 * writes. A message already claimed is skipped, and a reactor that throws rolls its claim back
 * with its writes, so the message is reacted to when it is next delivered.
 *
 * The provider wraps every Reactor tagged `billing.reactors` in one of these.
 */
final readonly class ReactorRunner implements MessageConsumer
{
    public function __construct(
        private ConnectionInterface $connection,
        private TenantContext $tenants,
        private Reactor $reactor,
    ) {}

    /**
     * @throws UnprojectableMessage when the message has no event id or no tenant
     */
    public function handle(Message $message): void
    {
        if (! Iter\contains($this->reactor->handles(), $message->payload()::class)) {
            return;
        }

        $eventId = Messages::eventId($message);
        $tenant = Messages::tenant($message);

        $this->tenants->within($tenant, fn () => $this->connection->transaction(function () use ($message, $eventId, $tenant): void {
            $claimed = $this->connection->table(ProjectionRunner::CLAIMS_TABLE)->insertOrIgnore([
                'projector' => 'reactor:'.$this->reactor->name(),
                'event_id' => $eventId,
                'tenant_id' => $tenant->toString(),
            ]);

            if ($claimed === 1) {
                $this->reactor->react($message);
            }
        }));
    }

    public function reactor(): Reactor
    {
        return $this->reactor;
    }
}
