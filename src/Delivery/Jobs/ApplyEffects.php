<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use JoelButcher\Billing\Laravel\Process\EffectOutbox;

/**
 * Applies every pending effect, oldest first.
 *
 * At most one waits in the queue at a time: a second queued drain would find nothing the first
 * does not apply. The lock is released when the job starts rather than when it ends, so an effect
 * committed while a drain makes its last pass still gets a drain of its own. Two drains running
 * at once is safe: each locks the oldest pending row of a process before applying it, so the
 * rows are still applied once each and in order. Commands it applies queue their own RelayMessages,
 * which queues the next ApplyEffects, so a flow carries on until no saga decides anything more.
 */
final class ApplyEffects implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** How long the uniqueness lock outlives a job that never finishes. */
    public int $uniqueFor = 300;

    public function __construct(?string $connection = null, ?string $queue = null)
    {
        $this->onConnection($connection);
        $this->onQueue($queue);
    }

    public function handle(EffectOutbox $outbox): void
    {
        while ($outbox->drain() > 0) {
            // Keep draining until nothing is pending.
        }
    }
}
