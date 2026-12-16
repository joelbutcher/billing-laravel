<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use Brick\Money\Money;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceEndingReturned;

/**
 * Says how much of a lender's early ending undid the sale of each order the advance paid for.
 *
 * Bind one if your lenders' advances pay for several orders at once. It is asked only when an ending
 * both undid part of the sales and left part owed again: the lender states one figure for the whole
 * ending, and which order it belongs to is a fact of your agreement.
 */
interface SplitsEarlyEndings
{
    /**
     * @return array<string, Money> what each order gave back, keyed by order id, adding up to the
     *                              ending's `undone`; an order left out gave nothing back
     */
    public function undoneByOrder(LenderAdvanceEndingReturned $ending): array;
}
