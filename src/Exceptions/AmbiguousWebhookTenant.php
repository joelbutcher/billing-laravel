<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;
use Psl\Str;

/**
 * Thrown when one webhook translates into commands for streams of more than one tenant. A
 * provider event belongs to one account, so this means references of different tenants collide:
 * put the provider account in the references your translator records and looks up.
 */
final class AmbiguousWebhookTenant extends LogicException implements BillingException
{
    /**
     * @param  list<string>  $tenants
     */
    public static function for(string $provider, string $eventId, array $tenants): self
    {
        return new self("The {$provider} webhook {$eventId} addresses streams of several tenants: ".Str\join($tenants, ', ').'.');
    }
}
