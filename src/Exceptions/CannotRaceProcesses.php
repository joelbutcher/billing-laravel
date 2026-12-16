<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use RuntimeException;

/**
 * Thrown by RacesProcesses when the race cannot be run or one of the racing processes failed.
 */
final class CannotRaceProcesses extends RuntimeException implements BillingException
{
    public static function withoutPcntl(): self
    {
        return new self('Racing processes needs the pcntl extension.');
    }

    public static function withoutTemporaryFile(): self
    {
        return new self('No temporary file could be created to collect a racing process\'s result.');
    }

    public static function forkFailed(): self
    {
        return new self('pcntl_fork() could not start a racing process.');
    }

    public static function processFailed(int $index, string $reason): self
    {
        return new self(sprintf('Racing process %d failed: %s', $index, $reason));
    }
}
