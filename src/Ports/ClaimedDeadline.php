<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Ports;

use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;

/**
 * A due deadline this caller won: the firing to deliver, and the process that asked for it.
 */
final readonly class ClaimedDeadline
{
    public function __construct(
        public ProcessStateKey $process,
        public DeadlineFired $firing,
    ) {}
}
