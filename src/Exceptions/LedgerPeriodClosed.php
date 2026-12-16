<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use JoelButcher\Billing\Contracts\Ledger\ClosedAccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use RuntimeException;

/**
 * Thrown when a money movement is dated inside an accounting period the ledger has closed.
 *
 * The ledger refuses the entry and records nothing. An unposted money movement must not pass
 * silently, so the message that carried it stays pending in the outbox and the relay stops on it
 * until the movement can be posted. Which open period a late movement belongs in is an accounting
 * judgement the adapter does not make for you.
 */
final class LedgerPeriodClosed extends RuntimeException implements BillingException
{
    public static function refusing(JournalSource $source, ClosedAccountingPeriod $refusal): self
    {
        return new self("The ledger refused {$source->type->value}:{$source->reference}: {$refusal->message()}");
    }
}
