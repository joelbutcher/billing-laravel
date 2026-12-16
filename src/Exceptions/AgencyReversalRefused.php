<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Laravel\Reactors\PlacementPosting\PlacementPosting;
use LogicException;

/**
 * Thrown when money given back cannot be taken out of the agency placement it reverses: the placement
 * has less left than the reversal asks for, it is taxed and the reversal states no tax, or one reversal covers several placements and nothing says
 * how it splits. Posting it gross would leave the principal owed money for a sale that was undone, so
 * the message fails, and parks, until someone settles it.
 */
final class AgencyReversalRefused extends LogicException implements BillingException
{
    public static function because(string $orderId, Transaction $reversal, string $why): self
    {
        return new self("Transaction {$reversal->id->value} cannot reverse the agency placement of order {$orderId}: {$why}");
    }

    public static function acrossSeveralOrders(Transaction $reversal): self
    {
        return new self(
            "Transaction {$reversal->id->value} gives back part of several orders, and an agency placement is reversed one order at a time. "
            .'Bind a '.PlacementPosting::class.' that splits it.',
        );
    }
}
