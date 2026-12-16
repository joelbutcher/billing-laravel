<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Projections\ReferenceConflict;
use LogicException;

/**
 * Thrown when a provider reference that already belongs to one stream, in one tenant, is recorded
 * against a different stream or tenant.
 *
 * A reference is how a webhook finds the money it moves, so it has exactly one owner. A second
 * owner means either two provider accounts issue overlapping references, which the account belongs
 * in the reference to prevent, or a reference was attached to the wrong payment or advance.
 * Either way, keeping the first owner silently would apply later webhooks to the wrong money.
 */
final class ConflictingGatewayReference extends LogicException implements BillingException
{
    public static function for(ExternalRef $ref, string $knownStream, TenantId $knownTenant, string $stream, TenantId $tenant): self
    {
        return new self(
            "The {$ref->provider->toString()} {$ref->type} reference \"{$ref->id}\" already belongs to the stream "
            ."\"{$knownStream}\" of tenant \"{$knownTenant->toString()}\", so it cannot be recorded against "
            ."\"{$stream}\" of tenant \"{$tenant->toString()}\".",
        );
    }

    public static function from(ReferenceConflict $conflict): self
    {
        return self::for($conflict->ref, $conflict->knownStream, $conflict->knownTenant, $conflict->stream, $conflict->tenant);
    }
}
