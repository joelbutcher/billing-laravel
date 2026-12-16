<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceRepository;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\LedgerRepository;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Infra\Financing\LenderAdvance;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerEntry;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLenderAdvance;
use JoelButcher\Billing\Laravel\Projections\ProjectionRunner;
use JoelButcher\Billing\Laravel\Tests\Feature\Delivery\MultiTenant;
use Psl\Collection\Vector;
use Psl\Vec;

/**
 * Two tenants may reuse an advance id, and a stored id such as an event id is only unique within
 * its tenant, so each of these tables keys its rows by tenant as well.
 */
final class TenantScopedPrimaryKeysTest extends ProjectionTestCase
{
    use MultiTenant;

    public function test_two_tenants_reusing_an_advance_id_each_get_their_own_row(): void
    {
        $this->as('tenant-a', fn () => $this->fund('900.00', 'adv_a'));
        $this->as('tenant-b', fn () => $this->fund('400.00', 'adv_b'));

        self::assertSame(2, BillingLenderAdvance::query()->withoutGlobalScope('billing-tenant')->where('advance_id', 'advance-1')->count());
        self::assertSame(90_000, $this->as('tenant-a', static fn (): int => BillingLenderAdvance::query()->findOrFail('advance-1')->amount));
        self::assertSame(40_000, $this->as('tenant-b', static fn (): int => BillingLenderAdvance::query()->findOrFail('advance-1')->amount));
    }

    public function test_one_event_id_posted_in_two_tenants_projects_a_ledger_entry_for_each(): void
    {
        $posted = $this->postedInTwoTenants();

        self::assertSame(
            ['tenant-a', 'tenant-b'],
            BillingLedgerEntry::query()->withoutGlobalScope('billing-tenant')->where('entry_id', $posted)->orderBy('tenant_id')->pluck('tenant_id')->all(),
        );
    }

    public function test_one_event_id_is_claimed_by_a_projector_once_in_each_tenant(): void
    {
        $posted = $this->postedInTwoTenants();

        self::assertSame(
            ['tenant-a', 'tenant-b'],
            DB::table('billing_projected_messages')->where('projector', 'ledger')->where('event_id', $posted)->orderBy('tenant_id')->pluck('tenant_id')->all(),
        );
    }

    /**
     * @param  non-empty-string  $reference
     */
    private function fund(string $amount, string $reference): void
    {
        $id = LenderAdvanceId::fromString('advance-1');

        $this->recording(function () use ($id, $amount, $reference): void {
            $this->resolve(LenderAdvanceRepository::class)->persist(LenderAdvance::fund(new FundLenderAdvance(
                $id,
                Provider::fromString('acme_lender'),
                new Vector([OrderId::fromString('ord-1')]),
                Money::of($amount, 'GBP'),
                new ExternalRef(Provider::fromString('acme_lender'), 'advance', $reference),
                TransactionId::fromString('txn-advance-1'),
                Instant::of(1_800_000_000),
            )));
        });
        $this->project($id);
    }

    /**
     * Posts a journal entry in tenant-a, projects it, then projects the same message as tenant-b's,
     * so both tenants hold an entry under one event id.
     *
     * @return string the event id
     */
    private function postedInTwoTenants(): string
    {
        $id = LedgerId::fromString('ledger-main');
        $source = JournalSource::fromEvent('billing.order.placed:ord-1');

        $this->as('tenant-a', function () use ($id, $source): void {
            $this->recording(function () use ($id, $source): void {
                $ledger = Ledger::open($id);
                $ledger->recordEntry($source, JournalEntry::of($source, Instant::of(1_800_000_000), new Vector([
                    JournalLine::debit(new AccountReference(AccountType::Asset, 'receivables'), Money::of('100.00', 'GBP')),
                    JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('100.00', 'GBP')),
                ])));
                $this->resolve(LedgerRepository::class)->persist($ledger);
            });
            $this->project($id);
        });

        $posted = Vec\filter(
            $this->as('tenant-a', fn (): array => $this->stream($id)),
            static fn (Message $message): bool => $message->payload() instanceof JournalEntryPosted,
        );
        self::assertCount(1, $posted);
        $message = $posted[0];

        $this->resolve(ProjectionRunner::class)->project($message->withHeader(MessageHeaders::TENANT_ID, 'tenant-b'));

        $eventId = $message->header(Header::EVENT_ID);
        self::assertIsString($eventId);

        return $eventId;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function as(string $tenant, callable $work): mixed
    {
        return $this->resolve(TenantContext::class)->within(TenantId::fromString($tenant), $work(...));
    }
}
