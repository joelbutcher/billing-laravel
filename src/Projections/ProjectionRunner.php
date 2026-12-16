<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections;

use EventSauce\EventSourcing\Message;
use Illuminate\Database\ConnectionInterface;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\UnprojectableMessage;
use Psl\Iter;
use Psl\Vec;

/**
 * Hands each message to every projector that reads it, exactly once.
 *
 * Delivery is at least once: a relay that crashes after projecting but before marking a message
 * consumed delivers it again. So for each projector the runner claims the message in
 * `billing_projected_messages`, keyed by projector name and event id, in the same transaction as
 * the projector's writes. A message already claimed is skipped, and a projector that throws rolls
 * its claim back with its writes, so the message is projected when it is next delivered.
 */
final readonly class ProjectionRunner
{
    public const string CLAIMS_TABLE = 'billing_projected_messages';

    /** @var list<Projector> */
    private array $projectors;

    public function __construct(
        private ConnectionInterface $connection,
        private TenantContext $tenants,
        Projector ...$projectors,
    ) {
        $this->projectors = Vec\values($projectors);
    }

    /**
     * @throws UnprojectableMessage when the message has no event id or no tenant
     */
    public function project(Message $message): void
    {
        $event = $message->payload()::class;
        $interested = Vec\filter(
            $this->projectors,
            static fn (Projector $projector): bool => Iter\contains($projector->handles(), $event),
        );

        if ($interested === []) {
            return;
        }

        $eventId = Messages::eventId($message);
        $tenant = Messages::tenant($message);

        $this->tenants->within($tenant, function () use ($interested, $message, $eventId, $tenant): void {
            foreach ($interested as $projector) {
                $this->connection->transaction(function () use ($projector, $message, $eventId, $tenant): void {
                    $claimed = $this->connection->table(self::CLAIMS_TABLE)->insertOrIgnore([
                        'projector' => $projector->name(),
                        'event_id' => $eventId,
                        'tenant_id' => $tenant->toString(),
                    ]);

                    if ($claimed === 1) {
                        $projector->project($message);
                    }
                });
            }
        });
    }
}
