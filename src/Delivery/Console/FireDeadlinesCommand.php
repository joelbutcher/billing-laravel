<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Ports\ClaimedDeadline;
use JoelButcher\Billing\Laravel\Ports\DatabaseDeadlineScheduler;
use JoelButcher\Billing\Laravel\Process\ProcessRunner;
use Psr\Clock\ClockInterface;

/**
 * Fires every deadline that has come due, by handing each firing back to the saga that asked for it.
 *
 * Each due deadline is claimed in the same transaction as its delivery, so two schedulers running
 * at once fire it once between them, and a delivery that fails is retried on the next run. A
 * failing delivery does not hold back the other due deadlines: they are fired first, then the run
 * fails with the first error. The saga compares the fired deadline with the one it holds, so a
 * deadline that was replaced or has been overtaken by a payment changes nothing. In auto mode it then queues ApplyEffects to carry
 * out what the sagas decided. Scheduled every minute.
 *
 * With --tenant it fires only that tenant's deadlines and leaves every other tenant's due.
 */
final class FireDeadlinesCommand extends Command
{
    protected $signature = 'billing:fire-deadlines {--limit=500 : The most deadlines to fire in one run}
        {--tenant= : Fire only the deadlines of this tenant}';

    protected $description = 'Fire the billing deadlines that have come due';

    public function handle(DatabaseDeadlineScheduler $deadlines, ProcessRunner $runner, ClockInterface $clock, Repository $config, Dispatcher $jobs): int
    {
        $limit = $this->option('limit');
        $limit = is_numeric($limit) ? max(1, (int) $limit) : 500;
        $tenant = $this->option('tenant');

        if ($tenant !== null && (! is_string($tenant) || $tenant === '')) {
            $this->components->error('The --tenant option needs a tenant id.');

            return self::FAILURE;
        }

        $now = Instants::now($clock);
        $fire = static fn (ClaimedDeadline $claim) => $runner->fire($claim, $now);

        try {
            $fired = $tenant === null
                ? $deadlines->fireDue($now, $limit, $fire)
                : $deadlines->fireDueFor(TenantId::fromString($tenant), $now, $limit, $fire);
        } finally {
            if ($config->get('billing.outbox.apply') === 'auto') {
                $connection = $config->get('billing.queue.connection');
                $queue = $config->get('billing.queue.name');

                $jobs->dispatch(new ApplyEffects(is_string($connection) ? $connection : null, is_string($queue) ? $queue : null));
            }
        }

        $this->components->info("Fired {$fired} deadlines.");

        return self::SUCCESS;
    }
}
