<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use RuntimeException;

/**
 * Thrown by a webhook translator when the webhook names a provider reference, or a stream, the
 * adapter has never recorded.
 *
 * Providers can deliver a webhook before the request that made the reference has finished, so
 * this is not a wiring mistake. The WebhookIngestor catches it, rolls the delivery back, logs it
 * as `unmatched` and answers 202, so the provider's redelivery is processed once the reference is
 * known.
 */
final class UnknownGatewayReference extends RuntimeException implements BillingException
{
    public static function for(ExternalRef $ref): self
    {
        return new self("No stream is known for the {$ref->provider->toString()} {$ref->type} reference \"{$ref->id}\".");
    }

    public static function forStream(string $stream): self
    {
        return new self("The webhook addresses the stream \"{$stream}\", which has recorded nothing the adapter can place in a tenant and workflow.");
    }
}
