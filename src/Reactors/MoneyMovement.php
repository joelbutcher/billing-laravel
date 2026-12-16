<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * One transaction for the ledger, and the orders whose sale it gives back, if it gives any back.
 *
 * @internal
 */
final readonly class MoneyMovement
{
    /**
     * @param  list<OrderId>  $givesBack  the orders the transaction reverses part of the sale of
     * @param  Transaction|null  $undoes  the earlier reversal this transaction undoes, for a refund the
     *                                    provider reversed
     */
    public function __construct(
        public Transaction $transaction,
        public array $givesBack = [],
        public ?Transaction $undoes = null,
    ) {}
}
