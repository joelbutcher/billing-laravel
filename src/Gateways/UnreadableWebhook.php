<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

/**
 * Why a webhook request could not be read as a provider event. It is answered with a 400, so the
 * provider shows the delivery as failed and nothing is logged against an event id.
 */
final readonly class UnreadableWebhook
{
    private function __construct(public string $reason) {}

    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
