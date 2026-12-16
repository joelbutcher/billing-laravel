<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use Illuminate\Database\ConnectionInterface;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\EventSourcing\TenantScopedIdEncoder;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Finds the workflow a stream belongs to: the correlation its latest event was recorded under.
 *
 * Checkout and webhooks act on streams that already exist, an order or a payment, and what they
 * record must carry the same correlation, or the sagas following that workflow never see it.
 */
final readonly class StreamWorkflows
{
    public function __construct(private ConnectionInterface $connection) {}

    /**
     * @return Option<CorrelationId> None when the stream has recorded nothing in the tenant
     */
    public function correlationOf(TenantId $tenant, string $stream): Option
    {
        $correlation = $this->connection->table('billing_events')
            ->where('tenant_id', $tenant->toString())
            ->where('aggregate_root_id', TenantScopedIdEncoder::for($tenant, $stream))
            ->orderByDesc('id')
            ->value('correlation_id');

        return is_string($correlation) && $correlation !== '' ? Some(CorrelationId::fromString($correlation)) : None();
    }
}
