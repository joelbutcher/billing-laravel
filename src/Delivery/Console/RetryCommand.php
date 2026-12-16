<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;
use JoelButcher\Billing\Laravel\Delivery\ParkedItem;
use JoelButcher\Billing\Laravel\Delivery\ParkedWork;

/**
 * Releases a parked message or effect, or every one with --all, and queues the relay and, in auto
 * mode, the effect drain to try it again. Each gets the failure policy's full number of attempts,
 * and what it held back follows it in order once it succeeds.
 */
final class RetryCommand extends Command
{
    protected $signature = 'billing:retry {kind? : message or effect}
        {id? : The row id}
        {--all : Release every parked message and effect}
        {--tenant= : With --all, release only this tenant\'s}';

    protected $description = 'Try a parked billing message or effect again';

    public function handle(ParkedWork $work, Repository $config, Dispatcher $jobs): int
    {
        if ($this->option('all') === true) {
            $tenant = $this->option('tenant');
            $released = $work->retryAll(is_string($tenant) && $tenant !== '' ? TenantId::fromString($tenant) : null);
            $this->queue($config, $jobs);
            $this->components->info("Released {$released} for retry.");

            return self::SUCCESS;
        }

        $kind = $this->argument('kind');
        $id = $this->argument('id');

        if (($kind !== ParkedItem::MESSAGE && $kind !== ParkedItem::EFFECT) || ! is_numeric($id)) {
            $this->components->error('Name a row as `billing:retry message 12` or `billing:retry effect 34`, or pass --all.');

            return self::FAILURE;
        }

        if (! $work->retry($kind, (int) $id)) {
            $this->components->error("{$kind} {$id} is not parked.");

            return self::FAILURE;
        }

        $this->queue($config, $jobs);
        $this->components->info("Released {$kind} {$id} for retry.");

        return self::SUCCESS;
    }

    private function queue(Repository $config, Dispatcher $jobs): void
    {
        $connection = $config->get('billing.queue.connection');
        $queue = $config->get('billing.queue.name');
        $connection = is_string($connection) ? $connection : null;
        $queue = is_string($queue) ? $queue : null;

        // The relay queues the drain itself in auto mode, once it has relayed.
        $jobs->dispatch(new RelayMessages($connection, $queue));

        if ($config->get('billing.outbox.apply') === 'auto') {
            $jobs->dispatch(new ApplyEffects($connection, $queue));
        }
    }
}
