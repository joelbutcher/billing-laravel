<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown by a fake provider when its own webhook does not get past the provider's configured
 * verifier or reader, which means the fake's gateway entry has been changed since it was
 * registered.
 */
final class FakeWebhookRefused extends LogicException implements BillingException
{
    public static function bySignature(string $provider, string $reason): self
    {
        return new self("The {$provider} fake's webhook was refused by its verifier: {$reason}");
    }

    public static function asUnreadable(string $provider, string $reason): self
    {
        return new self("The {$provider} fake's webhook could not be read: {$reason}");
    }
}
