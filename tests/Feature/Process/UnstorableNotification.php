<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process;

use Closure;

/**
 * A notification no store can keep: it holds a closure.
 */
final readonly class UnstorableNotification
{
    public function __construct(public Closure $callback) {}
}
