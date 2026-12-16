<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Testing;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\FakeWebhookRefused;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use JoelButcher\Billing\Laravel\Gateways\ConfiguredGatewayRegistry;
use JoelButcher\Billing\Laravel\Gateways\HmacWebhookSignature;
use JoelButcher\Billing\Laravel\Gateways\InvalidWebhookSignature;
use JoelButcher\Billing\Laravel\Gateways\UnreadableWebhook;
use JoelButcher\Billing\Laravel\Gateways\WebhookIngestor;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use Psl\Json;
use Psr\Clock\ClockInterface;

/**
 * How the fake providers deliver their webhooks: signed, verified and read as the webhook route
 * would, then handed straight to the WebhookIngestor.
 *
 * Each fake is configured with HmacWebhookSignature, so every webhook it sends is signed with its
 * provider's `signing.secret` and checked by the provider's configured verifier. A simulated
 * provider posting to the webhook route over HTTP signs its body with signatureHeaders().
 *
 * Each webhook gets an event id of the form `{provider}_evt_{ulid}`. The ingestor's idempotency
 * claims outlive any one fake, so the ids are unique across instances, requests and runs, never
 * numbered per instance.
 *
 * A simulated provider that names its event id and type differently overrides envelope(), and
 * configures a reader that reads them back from where it put them.
 */
trait SendsFakeWebhooks
{
    abstract public function provider(): Provider;

    abstract protected function container(): Container;

    /**
     * The headers that sign a webhook body for this provider: its signature header, when the
     * provider's verifier is HmacWebhookSignature, and nothing otherwise.
     *
     * @return array<string, string>
     */
    public function signatureHeaders(string $body): array
    {
        $verifier = $this->container()->make(ConfiguredGatewayRegistry::class)->verifier($this->provider());

        return $verifier instanceof HmacWebhookSignature ? [$verifier->header() => $verifier->sign($body)] : [];
    }

    /**
     * The tenant of the work in hand, which a fake looks its stream up in, since stream ids may
     * repeat across tenants. In multi-tenant mode, report an outcome inside the tenant that took
     * the payment.
     *
     * @throws MissingTenantContext in multi-tenant mode outside any tenant
     */
    protected function currentTenant(): TenantId
    {
        return $this->container()->make(TenantContext::class)->current();
    }

    /**
     * The fields that carry a webhook's event id and type, which the rest of its body is merged
     * into. By default they are `id` and `type`, where JsonWebhookReader looks for them.
     *
     * Override it to name them as the provider does, or to use the provider's own event names in
     * place of the fake's. The fake's type is passed in either way, so the override can map it.
     *
     * @param  non-empty-string  $eventId
     * @param  non-empty-string  $type  the fake's type, such as `charge.succeeded`
     * @return array<string, mixed>
     */
    protected function envelope(string $eventId, string $type): array
    {
        return ['id' => $eventId, 'type' => $type];
    }

    /**
     * @param  non-empty-string  $type
     * @param  array<string, mixed>  $payload  merged into the envelope()
     *
     * @throws FakeWebhookRefused when the provider's verifier or reader refuses the fake's webhook
     */
    protected function sendWebhook(string $type, array $payload): WebhookOutcome
    {
        $eventId = $this->provider()->toString().'_evt_'.Str::ulid();
        $body = Json\encode([...$this->envelope($eventId, $type), ...$payload]);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
        $request->headers->add($this->signatureHeaders($body));

        $gateways = $this->container()->make(ConfiguredGatewayRegistry::class);
        $provider = $this->provider()->toString();

        $gateways->verifier($this->provider())->verify($request)->inspectErr(
            static fn (InvalidWebhookSignature $refusal) => throw FakeWebhookRefused::bySignature($provider, $refusal->reason),
        );

        $event = $gateways->reader($this->provider())
            ->read($request, $this->provider(), Instants::now($this->container()->make(ClockInterface::class)))
            ->unwrapOrElse(static fn (UnreadableWebhook $unreadable) => throw FakeWebhookRefused::asUnreadable($provider, $unreadable->reason));

        return $this->container()->make(WebhookIngestor::class)->ingest($event);
    }

    /**
     * The verifier entries a fake registers: HmacWebhookSignature, keeping a secret and header
     * already configured for the provider so that every instance signs alike.
     *
     * @return array{verifier: class-string<HmacWebhookSignature>, signing: array<mixed>}
     */
    private static function signing(Container $app, string $name): array
    {
        $signing = $app->make('config')->get("billing.gateways.{$name}.signing");
        $signing = is_array($signing) ? $signing : [];
        $secret = $signing['secret'] ?? null;

        return [
            'verifier' => HmacWebhookSignature::class,
            'signing' => [...$signing, 'secret' => is_string($secret) && $secret !== '' ? $secret : Str::random(40)],
        ];
    }
}
