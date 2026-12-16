<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors\PlacementPosting;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use Superscript\Monads\Option\Option;

/**
 * Builds the journal entry an order's placement posts, and the entries that give some of it back.
 *
 * The provider binds PolicyPlacementPosting for the default chart and AgencyPlacementPosting for the
 * agency charts. Bind your own to post placements another way. Each placement's source is
 * `billing.order.placed:{orderId}`, so a placement is posted once.
 *
 * `reversalRefusalFor()` only asks. Every other method runs inside the transaction that posts what it
 * returns, once per message.
 */
interface PlacementPosting
{
    /**
     * The receivable, and where its value lands.
     *
     * @param  Message  $message  the stored `billing.order.placed` message, whose stream is the order
     * @return Option<JournalEntry> None when the placement moved nothing that can be posted
     */
    public function entryFor(OrderPlaced $placed, Message $message): Option;

    /**
     * A refund, a credit note or a refund to a lender that gives back part of the orders' sale.
     *
     * @return Option<JournalEntry> None to post it through the PostingPolicies like any other
     *                              transaction
     */
    public function reversalEntryFor(Transaction $reversal, OrderId ...$orders): Option;

    /**
     * Why the order's placement could not give this much back, asked before a refund is sent to the
     * provider. Refusing it once the provider has paid would be too late. Records nothing.
     *
     * @return Option<string> None when it could
     */
    public function reversalRefusalFor(Transaction $reversal, OrderId $order): Option;

    /**
     * A refund the provider reversed after it had succeeded.
     *
     * @param  Transaction  $reversal  the refund's own transaction, which `$restoration` undoes
     * @return Option<JournalEntry> None to post it through the PostingPolicies like any other
     *                              transaction
     */
    public function restorationEntryFor(Transaction $restoration, Transaction $reversal, OrderId ...$orders): Option;
}
