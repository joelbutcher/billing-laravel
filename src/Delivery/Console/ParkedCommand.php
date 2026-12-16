<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery\Console;

use Illuminate\Console\Command;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Delivery\ParkedItem;
use JoelButcher\Billing\Laravel\Delivery\ParkedWork;
use Psl\Str;
use Psl\Vec;

/**
 * Lists the parked messages and effects, or shows one of them in full.
 *
 * A parked message holds back the later messages of its stream, and a parked effect the later effects
 * of its process; everything else keeps flowing. Fix the cause, then `billing:retry`.
 */
final class ParkedCommand extends Command
{
    protected $signature = 'billing:parked {kind? : message or effect, to show one row in full}
        {id? : The row id}
        {--tenant= : List only the parked rows of this tenant}';

    protected $description = 'List the billing messages and effects that failed on every attempt';

    public function handle(ParkedWork $work): int
    {
        $kind = $this->argument('kind');
        $id = $this->argument('id');

        if ($kind !== null || $id !== null) {
            return $this->show($work, $kind, $id);
        }

        $tenant = $this->option('tenant');
        $parked = $work->parked(is_string($tenant) && $tenant !== '' ? TenantId::fromString($tenant) : null);

        if ($parked === []) {
            $this->components->info('Nothing is parked.');

            return self::SUCCESS;
        }

        $this->table(
            ['Kind', 'Id', 'Tenant', 'What', 'Holds back', 'Attempts', 'Parked at', 'Last error'],
            Vec\map($parked, static fn (ParkedItem $item): array => [
                $item->kind,
                $item->id,
                $item->tenantId ?? '',
                $item->subject,
                $item->kind === ParkedItem::MESSAGE ? 'stream '.($item->holding ?? '?') : 'process '.($item->holding ?? '?'),
                $item->attempts,
                $item->parkedAt ?? '',
                Str\truncate(Str\split($item->lastError ?? '', "\n")[0] ?? '', 0, 80, '…'),
            ]),
        );

        $this->components->warn(count($parked).' parked. Fix the cause, then run billing:retry.');

        return self::SUCCESS;
    }

    private function show(ParkedWork $work, mixed $kind, mixed $id): int
    {
        if (($kind !== ParkedItem::MESSAGE && $kind !== ParkedItem::EFFECT) || ! is_numeric($id)) {
            $this->components->error('Name a row as `billing:parked message 12` or `billing:parked effect 34`.');

            return self::FAILURE;
        }

        $item = $work->find($kind, (int) $id);

        if ($item === null) {
            $this->components->error("There is no {$kind} {$id}.");

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Kind', $item->kind);
        $this->components->twoColumnDetail('Id', (string) $item->id);
        $this->components->twoColumnDetail('Tenant', $item->tenantId ?? '');
        $this->components->twoColumnDetail($item->kind === ParkedItem::MESSAGE ? 'Event' : 'Effect', $item->subject);
        $this->components->twoColumnDetail($item->kind === ParkedItem::MESSAGE ? 'Stream' : 'Process', $item->holding ?? '');
        $this->components->twoColumnDetail('Attempts', (string) $item->attempts);
        $this->components->twoColumnDetail('Parked at', $item->parkedAt ?? 'not parked');
        $this->newLine();
        $this->line($item->lastError ?? 'No failure recorded.');

        return self::SUCCESS;
    }
}
