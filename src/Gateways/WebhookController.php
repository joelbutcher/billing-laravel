<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Shared\Instants;
use Psr\Clock\ClockInterface;

/**
 * Receives a provider's webhooks at `POST {billing.webhooks.prefix}/{provider}`.
 *
 * The route is outside the `web` middleware group, so it carries no session and no CSRF check,
 * and it is rate limited per provider by the `billing-webhooks` limiter (600 a minute). It answers:
 *
 * - 404 for a provider with no entry in `billing.gateways`;
 * - 401 when the provider's verifier refuses the signature, and for every request to a provider
 *   with no verifier configured: webhooks fail closed;
 * - 400 when the body cannot be read as an event;
 * - 202 for a webhook naming a reference the adapter has not recorded yet, so the provider keeps
 *   it and a redelivery can still match;
 * - 204 once it is processed, recognised as a duplicate, or ignored.
 */
final readonly class WebhookController
{
    public function __construct(
        private ConfiguredGatewayRegistry $gateways,
        private WebhookIngestor $ingestor,
        private ClockInterface $clock,
    ) {}

    public function __invoke(Request $request, string $provider): Response
    {
        if ($provider === '' || ! $this->gateways->isConfigured(Provider::fromString($provider))) {
            return new Response('', 404);
        }

        $from = Provider::fromString($provider);
        if ($this->gateways->verifier($from)->verify($request)->isErr()) {
            return new Response('', 401);
        }

        $read = $this->gateways->reader($from)->read($request, $from, Instants::now($this->clock));

        if ($read->isErr()) {
            return new Response($read->unwrapErr()->reason, 400);
        }

        return match ($this->ingestor->ingest($read->unwrap())) {
            WebhookOutcome::Unmatched => new Response('', 202),
            default => new Response('', 204),
        };
    }
}
