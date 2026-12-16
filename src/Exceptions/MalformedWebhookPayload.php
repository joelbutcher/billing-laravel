<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use RuntimeException;

/**
 * Thrown by a translator when a webhook of a type it models lacks a field that type needs.
 *
 * The WebhookIngestor rolls the delivery back and rethrows, so the provider retries it rather
 * than the event being dropped.
 */
final class MalformedWebhookPayload extends RuntimeException implements BillingException
{
    public static function missing(string $provider, string $type, string $field): self
    {
        return new self("The {$provider} `{$type}` webhook has no usable `{$field}`.");
    }
}
