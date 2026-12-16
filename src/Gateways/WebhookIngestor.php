<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use Illuminate\Database\ConnectionInterface;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\AmbiguousWebhookTenant;
use JoelButcher\Billing\Laravel\Exceptions\MisconfiguredGateway;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use JoelButcher\Billing\Laravel\Exceptions\UnknownGatewayReference;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use Psl\Dict;
use Psl\Json;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * Applies one webhook delivery, exactly once, and logs it to `billing_webhooks`.
 *
 * In one transaction it:
 *
 * 1. translates the event with the provider's translator, noting the tenant of every reference
 *    the translator resolves through GatewayReferences: the matched row says whose it is;
 * 2. finds the workflow of each stream the commands address, from that tenant's events. A command
 *    whose stream has recorded nothing yet joins the workflow of the stream the translator
 *    resolved, such as a lender's approval creating an agreement for the order its checkout was
 *    started for;
 * 3. claims `webhook:{provider}:{eventId}` through the IdempotencyGuard, inside that tenant;
 * 4. dispatches each command through the CommandBus, inside its stream's tenant and correlation,
 *    so the sagas following that workflow see what it records.
 *
 * A webhook is answered by what became of it:
 *
 * - `Processed`: its commands were applied.
 * - `Duplicate`: its event id was claimed by an earlier delivery, so nothing was applied.
 * - `Noted`: the translator resolved a reference but returned no commands, such as news of
 *   a payment that changes nothing. It is claimed and logged under the reference's tenant.
 * - `Ignored`: the translator returned no commands and resolved no reference, which is normal for
 *   events you do not model.
 * - `Unmatched`: the translator threw UnknownGatewayReference. Everything is rolled back, the claim
 *   included, and the delivery is logged with the error, so the provider's redelivery is
 *   processed once the reference is known.
 *
 * Anything else that goes wrong, such as an aggregate refusing a command, rolls back and throws,
 * and the provider retries the delivery.
 *
 * **Resolve a command for an existing stream through a reference recorded against that stream,**
 * not through a reference to another one. Only then does a webhook that arrives before the event
 * that creates its stream come back unmatched; otherwise its command joins the other stream's
 * workflow, the aggregate that does not exist yet refuses it, and the delivery throws.
 *
 * Verify the request before it gets here: the ingestor trusts that the event really comes from
 * the provider.
 */
final readonly class WebhookIngestor
{
    public const string LOG_TABLE = 'billing_webhooks';

    public function __construct(
        private ConnectionInterface $connection,
        private Translators $translators,
        private CommandBus $commands,
        private IdempotencyGuard $guard,
        private GatewayReferences $references,
        private StreamWorkflows $workflows,
        private TenantContext $tenants,
        private CorrelationContext $correlations,
    ) {}

    /**
     * @throws AmbiguousWebhookTenant when the translator resolved references of several tenants
     */
    public function ingest(RawGatewayEvent $event): WebhookOutcome
    {
        try {
            return $this->connection->transaction(fn (): WebhookOutcome => $this->apply($event));
        } catch (UnknownGatewayReference $unmatched) {
            $this->log($event, WebhookOutcome::Unmatched, null, $unmatched->getMessage());

            return WebhookOutcome::Unmatched;
        }
    }

    private function apply(RawGatewayEvent $event): WebhookOutcome
    {
        $translator = $this->translators->for($event->provider);

        // Mapped inside tracking(), so a translator that yields lazily still resolves its references there.
        [$commands, $matched, $streams] = $this->references->tracking(static fn (): array => Vec\map(
            $translator->translate($event),
            static fn (object $command): AddressedCommand => $command instanceof AddressedCommand
                ? $command
                : throw MisconfiguredGateway::notA($event->provider->toString(), 'translator\'s command', get_debug_type($command), AddressedCommand::class),
        ));

        if ($commands === [] && $matched === []) {
            $this->log($event, WebhookOutcome::Ignored, null, null);

            return WebhookOutcome::Ignored;
        }

        $tenant = $this->tenantOf($event, $commands, $matched);
        $addressed = Vec\map($commands, fn (AddressedCommand $command): array => [
            $command,
            $this->workflows->correlationOf($tenant, $command->target->toString())
                ->orElse(fn (): Option => $this->workflowOfMatched($tenant, $streams))
                ->unwrapOrElse(static fn () => throw UnknownGatewayReference::forStream($command->target->toString())),
        ]);

        return $this->tenants->within($tenant, function () use ($event, $tenant, $addressed): WebhookOutcome {
            if (! $this->guard->claim(IdempotencyKey::fromString("webhook:{$event->provider->toString()}:{$event->eventId}"))) {
                $this->log($event, WebhookOutcome::Duplicate, $tenant, null);

                return WebhookOutcome::Duplicate;
            }

            foreach ($addressed as [$command, $correlation]) {
                $this->correlations->within($correlation, fn () => $this->commands->dispatch($command));
            }

            $outcome = $addressed === [] ? WebhookOutcome::Noted : WebhookOutcome::Processed;
            $this->log($event, $outcome, $tenant, null);

            return $outcome;
        });
    }

    /**
     * The workflow of a command whose stream has recorded nothing yet, such as the credit
     * agreement a lender's point-of-sale approval creates: the workflow of the first stream the
     * translator resolved a reference to that has one.
     *
     * @param  list<non-empty-string>  $streams
     * @return Option<CorrelationId>
     */
    private function workflowOfMatched(TenantId $tenant, array $streams): Option
    {
        foreach ($streams as $stream) {
            $workflow = $this->workflows->correlationOf($tenant, $stream);

            if ($workflow->isSome()) {
                return $workflow;
            }
        }

        return None();
    }

    /**
     * The one tenant of the references the translator resolved. A translator that resolved none
     * offers no tenant, so in single-tenant mode the webhook runs as the single tenant and in
     * multi-tenant mode it is unmatched.
     *
     * @param  list<AddressedCommand>  $commands  not empty when no reference was matched
     * @param  list<TenantId>  $matched
     */
    private function tenantOf(RawGatewayEvent $event, array $commands, array $matched): TenantId
    {
        $tenants = Dict\reindex($matched, static fn (TenantId $tenant): string => $tenant->toString());

        if (count($tenants) > 1) {
            throw AmbiguousWebhookTenant::for($event->provider->toString(), $event->eventId, Vec\keys($tenants));
        }

        foreach ($tenants as $tenant) {
            return $tenant;
        }

        try {
            return $this->tenants->current();
        } catch (MissingTenantContext) {
            throw UnknownGatewayReference::forStream(($commands[0] ?? null)?->target->toString() ?? $event->eventId);
        }
    }

    private function log(RawGatewayEvent $event, WebhookOutcome $outcome, ?TenantId $tenant, ?string $error): void
    {
        $this->connection->table(self::LOG_TABLE)->insert([
            'provider' => $event->provider->toString(),
            'event_id' => $event->eventId,
            'type' => $event->type,
            'payload' => Json\encode($event->payload),
            'tenant_id' => $tenant?->toString(),
            'status' => $outcome->value,
            'error' => $error,
            'received_at' => Instants::toNative($event->receivedAt)->format('Y-m-d H:i:s'),
        ]);
    }
}
