<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\ClosedAccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\LedgerAggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\LedgerRepository;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\AgencyReversalRefused;
use JoelButcher\Billing\Laravel\Exceptions\LedgerPeriodClosed;
use JoelButcher\Billing\Laravel\Exceptions\UnpostableMessage;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Reactors\PlacementPosting\PlacementPosting;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\None;

/**
 * Posts every money movement to the tenant's ledger, `ledger-{tenantId}`.
 *
 * Nothing in the core posts to the ledger by itself. This reactor reacts to each fact that moves
 * money and records what the core's factories build from it:
 *
 * | Fact | Posting |
 * |---|---|
 * | `billing.order.placed` | the bound PlacementPosting's entry, when there is one |
 * | `billing.order.netted_to_credit` | a credit note to the customer's balance, carrying the tax it relieves |
 * | `billing.payment.captured`, `billing.payment.confirmed` | a charge |
 * | `billing.payment.disputed` | a chargeback |
 * | `billing.payment.dispute_resolved`, when won | a chargeback reversal for the disputed amount |
 * | `billing.payment.dispute_fee_charged` | a dispute fee |
 * | `billing.refund.succeeded`, `billing.refund.reversed` | the refund's own transaction, and its reversal |
 * | `billing.lender_advance.*` | the transactions the advance produced: two for an early ending that both undid part of the sale and left part owed again |
 * | `billing.lender_statement.net_recorded` | the statement's net |
 * | `billing.settlement.fee_recorded`, `billing.settlement.payout_recorded` | the event's transaction |
 * | `billing.balance.credited` (overpayment, prepayment, goodwill) | a balance credit typed by its source |
 * | `billing.balance.applied_to_order`, `billing.balance.application_reversed` | a balance debit, and the balance credit that undoes it |
 * | `billing.balance.withdrawal_paid` | a balance payout |
 * | `billing.balance.chargeback_recovered`, `billing.balance.chargeback_recovery_restored` | the recovery of a charged-back top-up, and its restoration with anything written off |
 * | `billing.balance.chargeback_owed_settled`, `billing.balance.chargeback_owed_written_off` | a balance debit, and a write-off |
 *
 * A balance credit from a refund or a credit note is not posted again here: `billing.refund.succeeded` and
 * `billing.order.netted_to_credit` already book that money. Two balance facts are left to you, because only you
 * know the other side of the entry: `billing.balance.debited`, and `billing.balance.chargeback_owed_paid_elsewhere`.
 *
 * A transaction that gives a sale back is offered to the PlacementPosting first, so an agent's books
 * take it out of what the placement credited. Everything else posts through the bound PostingPolicies
 * and ChartOfAccounts.
 *
 * Transactions built here take the id `txn-{eventId}`, so redelivering a fact can never post it
 * under a second id. A fact with more than one adds a suffix.
 *
 * **A closed period stops the stream.** The ledger refuses an entry dated before its last close; this
 * reactor raises LedgerPeriodClosed rather than drop the movement.
 */
final readonly class PostToLedger implements Reactor
{
    public function __construct(
        private LedgerRepository $ledgers,
        private MoneyMovements $movements,
        private PostingPolicies $posting,
        private ChartOfAccounts $chart,
        private PlacementPosting $placements,
        private TenantContext $tenants,
    ) {}

    public static function ledgerFor(TenantId $tenant): LedgerId
    {
        return LedgerId::fromString('ledger-'.$tenant->toString());
    }

    /**
     * The id of the transaction this reactor builds from the message, `txn-{eventId}`. A refund
     * names the charge it reverses by the id its `billing.payment.captured` or `billing.payment.confirmed` was
     * posted under.
     *
     * @param  non-empty-string|null  $part  tells a fact's further transactions apart from its first
     */
    public static function transactionIdOf(Message $message, ?string $part = null): TransactionId
    {
        return TransactionId::fromString('txn-'.Messages::eventId($message).($part === null ? '' : '-'.$part));
    }

    public static function reversesSupply(Transaction $transaction): bool
    {
        return $transaction->type instanceof ReversesSupply;
    }

    public function name(): string
    {
        return 'post-to-ledger';
    }

    public function handles(): array
    {
        return [OrderPlaced::class, ...MoneyMovements::FACTS];
    }

    /**
     * @throws LedgerPeriodClosed when the movement is dated inside a closed period
     * @throws UnpostableMessage when a stream did not produce the transaction its event names
     * @throws AgencyReversalRefused when an agency placement cannot give back what the movement takes
     */
    public function react(Message $message): void
    {
        $event = $message->payload();

        if ($event instanceof OrderPlaced) {
            $this->placements->entryFor($event, $message)->inspect(function (JournalEntry $entry): void {
                $this->post(static fn (LedgerAggregateRoot $ledger): Result => $ledger->recordEntry($entry->source, $entry), $entry->source);
            });

            return;
        }

        foreach ($this->movements->of($message) as $movement) {
            $transaction = $movement->transaction;
            $entry = $this->placementEntryFor($movement)->unwrapOrElse(fn (): JournalEntry => $this->posting->post($transaction, $this->chart));

            $this->post(static fn (LedgerAggregateRoot $ledger): Result => $ledger->recordTransaction($transaction, $entry), $entry->source);
        }
    }

    /**
     * @return Option<JournalEntry>
     */
    private function placementEntryFor(MoneyMovement $movement): Option
    {
        return match (true) {
            $movement->givesBack === [] => None(),
            $movement->undoes !== null => $this->placements->restorationEntryFor($movement->transaction, $movement->undoes, ...$movement->givesBack),
            default => $this->placements->reversalEntryFor($movement->transaction, ...$movement->givesBack),
        };
    }

    /**
     * Records on the tenant's ledger and persists it, refusing loudly into a closed period.
     *
     * @param  callable(LedgerAggregateRoot): Result<JournalSource, ClosedAccountingPeriod>  $record
     *
     * @throws LedgerPeriodClosed
     */
    private function post(callable $record, JournalSource $source): void
    {
        $ledger = $this->ledgers->retrieve(self::ledgerFor($this->tenants->current()));

        $result = $record($ledger);

        if ($result->isErr()) {
            throw LedgerPeriodClosed::refusing($source, $result->unwrapErr());
        }

        $this->ledgers->persist($ledger);
    }
}
