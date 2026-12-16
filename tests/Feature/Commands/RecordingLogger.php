<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Commands;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Keeps every record it is given, so a test can assert what a handler logged.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
    public array $records = [];

    /**
     * @param  array<array-key, mixed>  $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}
