<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Laravel\Exceptions\MisaddressedCommand;

/**
 * Checks that a command naming its own stream is addressed to that same stream.
 */
final class Addressing
{
    public static function assertSame(AggregateRootId $target, AggregateRootId $named, object $command): void
    {
        if ($target::class !== $named::class || $target->toString() !== $named->toString()) {
            throw MisaddressedCommand::between($command::class, $named->toString(), $target->toString());
        }
    }
}
