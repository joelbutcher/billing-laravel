<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use LogicException;

/**
 * Thrown when `billing.ledger.chart` names a chart the adapter does not ship. It is
 * `default`, `agency` or `agency_segregated`; to post to accounts of your own, bind your own ChartOfAccounts and
 * PlacementPosting instead.
 */
final class InvalidLedgerChart extends LogicException implements BillingException
{
    public static function named(mixed $chart): self
    {
        $name = is_string($chart) ? "\"{$chart}\"" : get_debug_type($chart);

        return new self("billing.ledger.chart is {$name}; expected \"default\", \"agency\" or \"agency_segregated\".");
    }
}
