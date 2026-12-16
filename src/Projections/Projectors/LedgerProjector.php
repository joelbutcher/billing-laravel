<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Projectors;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerEntry;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerLine;
use JoelButcher\Billing\Laravel\Projections\Projector;
use JoelButcher\Billing\Laravel\Projections\Values;
use Psl\Vec;

/**
 * Keeps `billing_ledger_entries` and `billing_ledger_lines`: every journal entry posted, with its
 * lines in the order they were posted.
 */
final readonly class LedgerProjector implements Projector
{
    public function __construct(
        private TenantContext $tenants,
    ) {}

    public function name(): string
    {
        return 'ledger';
    }

    public function handles(): array
    {
        return [JournalEntryPosted::class];
    }

    public function project(Message $message): void
    {
        $event = $message->payload();

        if (! $event instanceof JournalEntryPosted) {
            return;
        }

        $entryId = Messages::eventId($message);
        $tenant = $this->tenants->current()->toString();
        $entry = $event->entry;

        BillingLedgerEntry::query()->insert([
            'entry_id' => $entryId,
            'ledger_id' => Messages::stream($message),
            'source' => "{$entry->source->type->value}:{$entry->source->reference}",
            'posted_at' => Values::timestamp($entry->occurredAt),
            'tenant_id' => $tenant,
        ]);

        BillingLedgerLine::query()->insert(Vec\map($entry->lines, static fn (JournalLine $line): array => [
            'entry_id' => $entryId,
            'account' => $line->account->code,
            'side' => $line->side->value,
            'currency' => $line->amount->getCurrency()->getCurrencyCode(),
            'amount' => Values::minor($line->amount),
            'tenant_id' => $tenant,
        ]));
    }
}
