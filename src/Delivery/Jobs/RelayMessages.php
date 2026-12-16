<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use JoelButcher\Billing\Laravel\Delivery\Relay;

/**
 * Delivers the messages waiting in the outbox.
 *
 * The command bus queues one after every dispatch commits, on the connection and queue named by
 * `billing.queue`. It relays until the outbox is empty, then, when
 * `billing.outbox.apply` is `auto`, queues ApplyEffects to apply what the sagas decided.
 *
 * When another relay is running, the job waits up to WAIT_SECONDS for it to finish rather than
 * leaving the work to it, since that relay may have read its last batch before this job's commit.
 * A job lost in a crash, or one that waited in vain, is covered by the scheduled `billing:relay`
 * sweep.
 */
final class RelayMessages implements ShouldQueue
{
    use Queueable;

    public const int WAIT_SECONDS = 10;

    public function __construct(?string $connection = null, ?string $queue = null)
    {
        $this->onConnection($connection);
        $this->onQueue($queue);
    }

    public function handle(Relay $relay, Repository $config, Dispatcher $jobs): void
    {
        while ($relay->relayBatch(waitSeconds: self::WAIT_SECONDS) > 0) {
            // Keep relaying until a batch comes back empty.
        }

        if ($config->get('billing.outbox.apply') === 'auto') {
            $jobs->dispatch(new ApplyEffects($this->connection, $this->queue));
        }
    }
}
