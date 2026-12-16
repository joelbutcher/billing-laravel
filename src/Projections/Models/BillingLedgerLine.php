<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

/**
 * One line of a journal entry. The amount is always positive; `side` says which way it moves.
 *
 * @property-read int $id
 * @property-read string $entry_id
 * @property-read string $account the account code
 * @property-read string $side `debit` or `credit`
 * @property-read non-empty-string $currency
 * @property-read int $amount minor units
 * @property-read string $tenant_id
 */
final class BillingLedgerLine extends BillingReadModel
{
    protected $table = 'billing_ledger_lines';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}
