<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown on boot, or when an adapter is first resolved, when an entry in
 * `billing.gateways` cannot do what it is configured for: an adapter that does not
 * implement the capability it is listed under, a translator or verifier of the wrong type, or an
 * adapter that answers for a different provider than the one it is configured for.
 */
final class MisconfiguredGateway extends LogicException implements BillingException
{
    public static function notA(string $provider, string $role, mixed $class, string $expected): self
    {
        $given = is_string($class) ? $class : get_debug_type($class);

        return new self("billing.gateways.{$provider}: the {$role} {$given} does not implement {$expected}.");
    }

    public static function unknownCapability(string $provider, mixed $capability): self
    {
        $given = is_string($capability) ? $capability : get_debug_type($capability);

        return new self("billing.gateways.{$provider}: {$given} is not a gateway capability.");
    }

    public static function answersFor(string $provider, string $class, string $actual): self
    {
        return new self("billing.gateways.{$provider}: {$class} answers for the provider \"{$actual}\".");
    }

    public static function missingSigningSecret(string $provider): self
    {
        return new self("billing.gateways.{$provider}.signing.secret must be a non-empty string to verify its webhooks.");
    }

    public static function malformed(string $provider): self
    {
        return new self("billing.gateways.{$provider} must be an array with a `capabilities` map of capability interface to adapter class.");
    }
}
