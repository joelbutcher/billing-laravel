<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

use Brick\Money\Money;
use Illuminate\Database\Eloquent\Relations\HasMany;
use JoelButcher\Billing\Laravel\Projections\Values;

/**
 * One order's allocation: the obligation and how much funding covers it. `allocated` is what was
 * applied, so an overpayment never takes it past the obligation.
 *
 * @property-read string $allocation_id
 * @property-read string $order_id
 * @property-read non-empty-string $currency
 * @property-read int $obligation minor units
 * @property-read int $allocated minor units
 * @property-read string $tenant_id
 */
final class BillingAllocation extends BillingReadModel
{
    protected $table = 'billing_allocations';

    protected $primaryKey = 'allocation_id';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @return HasMany<BillingAllocationSource, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(BillingAllocationSource::class, 'allocation_id', 'allocation_id');
    }

    public function allocatedMoney(): Money
    {
        return Values::money($this->allocated, $this->currency);
    }

    /**
     * What the order can still absorb, never below zero.
     */
    public function outstanding(): Money
    {
        return Values::money(max(0, $this->obligation - $this->allocated), $this->currency);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['obligation' => 'integer', 'allocated' => 'integer'];
    }
}
