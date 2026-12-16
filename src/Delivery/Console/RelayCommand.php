<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Delivery\Relay;
use JoelButcher\Billing\Laravel\Process\EffectOutbox;

/**
 * Relays the outbox until nothing more may be delivered, then, in auto mode, queues ApplyEffects
 * when it relayed anything or an effect is due, such as one whose back-off after a failure has run out.
 *
 * Scheduled every minute as the sweep that catches a RelayMessages job lost in a crash. With
 * `--loop` it keeps relaying, pausing a second whenever the outbox is empty, for running the relay
 * as a long-lived process instead of on the queue.
 */
final class RelayCommand extends Command
{
    protected $signature = 'billing:relay {--loop : Keep relaying until the process is stopped}';

    protected $description = 'Deliver pending billing messages to the projections, reactors and sagas';

    public function handle(Relay $relay, EffectOutbox $effects, Repository $config, Dispatcher $jobs): int
    {
        do {
            $relayed = 0;

            while (($batch = $relay->relayBatch()) > 0) {
                $relayed += $batch;
            }

            if ($config->get('billing.outbox.apply') === 'auto' && ($relayed > 0 || $effects->hasEffectsDue())) {
                $jobs->dispatch(new ApplyEffects(self::queueSetting($config, 'connection'), self::queueSetting($config, 'name')));
            }

            $this->components->info("Relayed {$relayed} messages.");

            if ($this->option('loop') === true && $relayed === 0) {
                sleep(1);
            }
        } while ($this->option('loop') === true);

        return self::SUCCESS;
    }

    private static function queueSetting(Repository $config, string $key): ?string
    {
        $value = $config->get('billing.queue.'.$key);

        return is_string($value) ? $value : null;
    }
}
