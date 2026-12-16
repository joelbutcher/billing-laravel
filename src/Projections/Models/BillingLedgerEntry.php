<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One posted journal entry. `entry_id` is the id of the event that posted it, and `source` is the
 * journal source as `{type}:{reference}`, which the ledger never posts twice.
 *
 * @property-read string $entry_id
 * @property-read string $ledger_id
 * @property-read string $source
 * @property-read CarbonImmutable|null $posted_at
 * @property-read string $tenant_id
 */
final class BillingLedgerEntry extends BillingReadModel
{
    protected $table = 'billing_ledger_entries';

    protected $primaryKey = 'entry_id';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @return HasMany<BillingLedgerLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(BillingLedgerLine::class, 'entry_id', 'entry_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['posted_at' => 'immutable_datetime'];
    }
}
