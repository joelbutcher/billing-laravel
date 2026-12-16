<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery\Console;

use Illuminate\Console\Command;
use JoelButcher\Billing\Laravel\Delivery\ParkedItem;
use JoelButcher\Billing\Laravel\Delivery\ParkedWork;

/**
 * Gives up on a parked message or effect for good.
 *
 * This is a business decision, not a cleanup. A discarded message never reaches the projections,
 * reactors or sagas. A discarded effect is never applied, and the saga that decided it waits for an
 * outcome that will not come. Prefer fixing the cause and running `billing:retry`.
 */
final class DiscardCommand extends Command
{
    protected $signature = 'billing:discard {kind : message or effect}
        {id : The row id}
        {--reason= : Why, recorded on the row and in the log}
        {--force : Discard without asking}';

    protected $description = 'Give up on a parked billing message or effect for good';

    public function handle(ParkedWork $work): int
    {
        $kind = $this->argument('kind');
        $id = $this->argument('id');

        if (($kind !== ParkedItem::MESSAGE && $kind !== ParkedItem::EFFECT) || ! is_numeric($id)) {
            $this->components->error('Name a row as `billing:discard message 12` or `billing:discard effect 34`.');

            return self::FAILURE;
        }

        $consequence = $kind === ParkedItem::MESSAGE
            ? 'It will never reach the projections, reactors or sagas.'
            : 'It will never be applied, and its saga will wait for an outcome that never comes.';

        if ($this->option('force') !== true && ! $this->confirm("Discard {$kind} {$id}? {$consequence}")) {
            $this->components->info('Nothing was discarded.');

            return self::SUCCESS;
        }

        $reason = $this->option('reason');

        if (! $work->discard($kind, (int) $id, is_string($reason) ? $reason : '')) {
            $this->components->error("{$kind} {$id} is not parked.");

            return self::FAILURE;
        }

        $this->components->warn("Discarded {$kind} {$id}. {$consequence}");

        return self::SUCCESS;
    }
}
