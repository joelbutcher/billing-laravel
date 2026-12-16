<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use Brick\Money\Money;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceEndingReturned;
use JoelButcher\Billing\Laravel\Reactors\SplitsEarlyEndings;
use LogicException;

/**
 * Thrown when a lender ends one agreement early, the agreement paid for several orders, and part of what
 * the lender took undid a sale while the rest is owed again. The lender states one figure for each part,
 * not one per order, so only the application can say which orders were undone. Bind a SplitsEarlyEndings.
 */
final class UnsplitEarlyEnding extends LogicException implements BillingException
{
    public static function for(LenderAdvanceEndingReturned $ending): self
    {
        return new self(
            "The early ending of advance {$ending->advance->value} undid {$ending->undone} of sales across several orders. "
            .'Bind a '.SplitsEarlyEndings::class.' that says how much of it each order gave back.',
        );
    }

    public static function unbalanced(LenderAdvanceEndingReturned $ending, Money $split): self
    {
        return new self("The early ending of advance {$ending->advance->value} undid {$ending->undone}, but its split across the orders adds up to {$split}.");
    }
}
