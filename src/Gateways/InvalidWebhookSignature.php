<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

/**
 * Why a webhook request's signature was refused. The request is answered with a 401 and nothing
 * in it is read or logged.
 */
final readonly class InvalidWebhookSignature
{
    private function __construct(public string $reason) {}

    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
