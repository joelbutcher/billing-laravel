<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery\Console;

use Illuminate\Console\Command;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Delivery\ParkedWork;
use Psl\Json;

/**
 * Shows how far delivery is behind: messages waiting for the relay and effects waiting for the
 * drain, how long the oldest of each has waited, and how many are backing off or parked.
 *
 * A growing oldest age with nothing parked is a stall too: a relay or a queue worker that is not
 * running. With --fail-when-parked it exits non-zero while anything is parked, for a health check.
 */
final class StatusCommand extends Command
{
    protected $signature = 'billing:status {--tenant= : Report one tenant only}
        {--json : Print the figures as JSON}
        {--fail-when-parked : Exit non-zero while anything is parked}';

    protected $description = 'Show the billing relay and effect drain backlog';

    public function handle(ParkedWork $work): int
    {
        $tenant = $this->option('tenant');
        $status = $work->status(is_string($tenant) && $tenant !== '' ? TenantId::fromString($tenant) : null);

        if ($this->option('json') === true) {
            $this->line(Json\encode($status));
        } else {
            $this->table(
                ['', 'Pending', 'Backing off', 'Parked', 'Oldest waiting'],
                [
                    ['Messages (relay)', $status['messages']['pending'], $status['messages']['backing_off'], $status['messages']['parked'], self::age($status['messages']['oldest_age_seconds'])],
                    ['Effects (drain)', $status['effects']['pending'], $status['effects']['backing_off'], $status['effects']['parked'], self::age($status['effects']['oldest_age_seconds'])],
                ],
            );
        }

        $parked = $status['messages']['parked'] + $status['effects']['parked'];

        return $this->option('fail-when-parked') === true && $parked > 0 ? self::FAILURE : self::SUCCESS;
    }

    private static function age(?int $seconds): string
    {
        return $seconds === null ? '-' : "{$seconds}s";
    }
}
