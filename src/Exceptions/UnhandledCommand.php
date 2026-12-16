<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when the command bus has no handler for a command sent to a given type of stream.
 *
 * Every core command is handled, so reaching this means a command was addressed to the wrong kind
 * of stream (an order command sent to a payment id, say), or an application command was dispatched
 * without a handler tagged for it.
 */
final class UnhandledCommand extends LogicException implements BillingException
{
    /**
     * @param  class-string  $command
     * @param  class-string  $target
     */
    public static function for(string $command, string $target): self
    {
        return new self("No command handler handles {$command} sent to a {$target} stream.");
    }
}
