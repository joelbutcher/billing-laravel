<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections;

use Closure;
use EventSauce\EventSourcing\AggregateRootId;
use Illuminate\Database\ConnectionInterface;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\ConflictingGatewayReference;
use JoelButcher\Billing\Laravel\Exceptions\UnknownGatewayReference;
use Psl\Vec;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;
use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Maps a provider's reference back to the stream it belongs to, and that stream's tenant, so a
 * webhook naming that reference is applied to the right payment or advance in the right tenant.
 *
 * A reference is keyed by provider, type and id, and belongs to one stream of one tenant for good.
 * Lookups are not scoped to a tenant, because a webhook's tenant is not known until its reference
 * is found: the row that matches says whose it is. **When tenants use separate provider accounts,
 * put the account in the reference's type or id**, or two accounts' references could collide.
 */
final readonly class GatewayReferences
{
    public const string TABLE = 'billing_gateway_references';

    private ReferenceTracking $tracking;

    public function __construct(
        private ConnectionInterface $connection,
        private TenantContext $tenants,
    ) {
        $this->tracking = new ReferenceTracking;
    }

    /**
     * Records the reference against the stream, under the current tenant. Recording the same
     * mapping again changes nothing.
     *
     * @throws ConflictingGatewayReference when the reference already belongs to another stream or
     *                                     another tenant
     */
    public function record(ExternalRef $ref, AggregateRootId $id): void
    {
        $this->recordUnlessConflicting($ref, $id)->inspectErr(
            static fn (ReferenceConflict $conflict) => throw ConflictingGatewayReference::from($conflict),
        );
    }

    /**
     * Records the reference against the stream, under the current tenant, or answers with the
     * conflict when the reference already belongs to another stream or tenant. A conflicting
     * reference keeps its first owner. Use this where a conflict must not stop the work, such as
     * a projection or a charge the provider has already taken; record() raises it instead.
     *
     * @return Result<null, ReferenceConflict>
     */
    public function recordUnlessConflicting(ExternalRef $ref, AggregateRootId $id): Result
    {
        $tenant = $this->tenants->current();
        $stream = $id->toString();

        $inserted = $this->connection->table(self::TABLE)->insertOrIgnore([
            'provider' => $ref->provider->toString(),
            'kind' => $ref->type,
            'reference' => $ref->id,
            'aggregate_root_id' => $stream,
            'tenant_id' => $tenant->toString(),
        ]);

        if ($inserted === 1) {
            return Ok(null);
        }

        return $this->find($ref)->mapOr(
            Ok(null),
            static fn (RecordedReference $known): Result => $known->stream === $stream && $known->tenant->equals($tenant)
                ? Ok(null)
                : Err(new ReferenceConflict($ref, $known->stream, $known->tenant, $stream, $tenant)),
        );
    }

    /**
     * The stream the reference was recorded against and its tenant, or None for a reference never
     * seen.
     *
     * @return Option<RecordedReference>
     */
    public function find(ExternalRef $ref): Option
    {
        $row = $this->connection->table(self::TABLE)
            ->where('provider', $ref->provider->toString())
            ->where('kind', $ref->type)
            ->where('reference', $ref->id)
            ->first(['aggregate_root_id', 'tenant_id']);

        $stream = $row->aggregate_root_id ?? null;
        $tenant = $row->tenant_id ?? null;

        return is_string($stream) && $stream !== '' && is_string($tenant) && $tenant !== ''
            ? Some(new RecordedReference($stream, TenantId::fromString($tenant)))
            : None();
    }

    /**
     * The id of the stream the reference was recorded against. Webhook translators call this to
     * address the command a webhook implies; the WebhookIngestor, which tracks every reference
     * resolved during translation, then runs the commands in the tenant those references belong to.
     *
     * @return non-empty-string
     *
     * @throws UnknownGatewayReference for a reference never seen, which the WebhookIngestor logs
     *                                 as unmatched so a redelivery can still match
     */
    public function resolve(ExternalRef $ref): string
    {
        $known = $this->find($ref)->unwrapOrElse(static fn () => throw UnknownGatewayReference::for($ref));
        $this->tracking->matched($known);

        return $known->stream;
    }

    /**
     * Runs the work and returns what it returned, with the tenant of every reference resolve()
     * matched while it ran, and the stream each one belongs to, both in the order they were
     * matched.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return array{T, list<TenantId>, list<non-empty-string>}
     */
    public function tracking(Closure $work): array
    {
        $this->tracking->open();

        try {
            $result = $work();
        } finally {
            $matched = $this->tracking->close();
        }

        return [
            $result,
            Vec\map($matched, static fn (RecordedReference $known): TenantId => $known->tenant),
            Vec\map($matched, static fn (RecordedReference $known): string => $known->stream),
        ];
    }

    /**
     * The provider's reference of the given type recorded against a stream of the tenant, or None
     * when there is none. A payment holds one charge reference and a refund one refund
     * reference, so this is how a fake provider finds what a real one would name in its webhook
     * for that stream. Stream ids may repeat across tenants, so the tenant is always named.
     *
     * @param  non-empty-string  $type
     * @return Option<ExternalRef>
     */
    public function referenceOf(AggregateRootId $id, Provider $provider, string $type, TenantId $tenant): Option
    {
        $reference = $this->connection->table(self::TABLE)
            ->where('aggregate_root_id', $id->toString())
            ->where('provider', $provider->toString())
            ->where('kind', $type)
            ->where('tenant_id', $tenant->toString())
            ->value('reference');

        return is_string($reference) && $reference !== '' ? Some(new ExternalRef($provider, $type, $reference)) : None();
    }

    /**
     * The reference of the given type recorded against a stream of the tenant, whichever provider
     * issued it, or None when there is none. A checkout service acting on a stream it opened, such
     * as capturing a payment's authorization, finds the provider from it.
     *
     * @param  non-empty-string  $type
     * @return Option<ExternalRef>
     */
    public function referenceOfType(AggregateRootId $id, string $type, TenantId $tenant): Option
    {
        $row = $this->connection->table(self::TABLE)
            ->where('aggregate_root_id', $id->toString())
            ->where('kind', $type)
            ->where('tenant_id', $tenant->toString())
            ->first(['provider', 'reference']);

        $provider = $row->provider ?? null;
        $reference = $row->reference ?? null;

        return is_string($provider) && $provider !== '' && is_string($reference) && $reference !== ''
            ? Some(new ExternalRef(Provider::fromString($provider), $type, $reference))
            : None();
    }
}
