<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use UnexpectedValueException;

/**
 * Thrown when stored saga state cannot be rebuilt into the value it was saved from.
 *
 * Every field a saga keeps is stored, and a mapper never fills a missing one with a default: a
 * guessed field is something the saga would silently get wrong (a planned return read
 * back as unplanned is taken out of its order twice). The message names the state or value class and the
 * key, so the row can be found and repaired, or backfilled from the event store.
 */
final class MalformedProcessState extends UnexpectedValueException implements BillingException
{
    /**
     * @param  class-string  $class
     */
    public static function missingKey(string $class, string $key): self
    {
        return new self("Stored {$class} has no `{$key}` key. Every field is stored; none is defaulted.");
    }

    /**
     * @param  class-string  $class
     */
    public static function invalidValue(string $class, string $key, string $reason): self
    {
        return new self("Stored {$class} has an invalid `{$key}`: {$reason}");
    }

    /**
     * @param  class-string  $class
     */
    public static function unreachable(string $class, string $reason): self
    {
        return new self("Stored {$class} describes a value no sequence of facts produces: {$reason}");
    }
}
