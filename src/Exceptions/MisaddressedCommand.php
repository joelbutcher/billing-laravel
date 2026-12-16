<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when a command names one stream in its payload and is addressed to another.
 *
 * The envelope's target decides which stream is retrieved and written, and a creating command
 * builds its stream from the id in its payload. When the two disagree, applying the command would
 * write to a stream the caller did not address, so it is refused before anything is recorded.
 */
final class MisaddressedCommand extends LogicException implements BillingException
{
    /**
     * @param  class-string  $command
     */
    public static function between(string $command, string $named, string $target): self
    {
        return new self("{$command} names the stream `{$named}` but was addressed to `{$target}`.");
    }
}
