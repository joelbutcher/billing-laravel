<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\LedgerRepository;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerEntry;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerLine;
use Psl\Collection\Vector;

final class LedgerProjectorTest extends ProjectionTestCase
{
    public function test_a_posted_entry_is_projected_with_its_lines(): void
    {
        $id = LedgerId::fromString('ledger-main');
        $source = JournalSource::fromEvent('billing.order.placed:ord-1');

        $this->recording(function () use ($id, $source): void {
            $ledger = Ledger::open($id);
            $ledger->recordEntry($source, JournalEntry::of($source, Instant::of(1_800_000_000), new Vector([
                JournalLine::debit(new AccountReference(AccountType::Asset, 'receivables'), Money::of('112.00', 'GBP')),
                JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('100.00', 'GBP')),
                JournalLine::credit(new AccountReference(AccountType::Liability, 'tax:LEVY'), Money::of('12.00', 'GBP')),
            ])));
            $this->resolve(LedgerRepository::class)->persist($ledger);
        });
        $this->project($id);

        $entry = BillingLedgerEntry::query()->sole();
        self::assertSame('ledger-main', $entry->ledger_id);
        self::assertSame('event:billing.order.placed:ord-1', $entry->source);
        self::assertSame(1_800_000_000, $entry->posted_at?->getTimestamp());

        self::assertSame(
            [['receivables', 'debit', 11_200, 'GBP'], ['revenue', 'credit', 10_000, 'GBP'], ['tax:LEVY', 'credit', 1_200, 'GBP']],
            BillingLedgerLine::query()->where('entry_id', $entry->entry_id)->orderBy('id')->get()
                ->map(static fn (BillingLedgerLine $line): array => [$line->account, $line->side, $line->amount, $line->currency])
                ->all(),
        );
    }
}
