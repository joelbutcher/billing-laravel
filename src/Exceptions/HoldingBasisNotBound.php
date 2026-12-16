<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use JoelButcher\Billing\Contracts\Ledger\HoldingBasisRouting;
use LogicException;

/**
 * Thrown when `billing.ledger.chart` is `agency_segregated` but nothing says which bank account holds
 * each movement of money. Bind a HoldingBasisRouting in a service provider's register() method: the
 * core ships SingleBasis and BasisPerProvider.
 */
final class HoldingBasisNotBound extends LogicException implements BillingException
{
    public static function forSegregatedChart(): self
    {
        return new self(
            'billing.ledger.chart is "agency_segregated", but no '.HoldingBasisRouting::class.' is bound. '
            .'Bind SingleBasis, BasisPerProvider or one of your own.',
        );
    }
}
