<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use JoelButcher\Billing\Laravel\Projections\Values;

/**
 * One advance a lender paid for one or more orders, what has gone back to the lender out of it, and the
 * commission the lender stated. The agreement behind it is the application's own record.
 *
 * @property-read string $advance_id
 * @property-read string $lender
 * @property-read string $reference the lender's own reference for the advance
 * @property-read list<string> $order_ids
 * @property-read non-empty-string $currency
 * @property-read int $amount minor units
 * @property-read int $returned minor units: everything that went back to the lender
 * @property-read int $refunded minor units: the part of `returned` that undid a sale
 * @property-read int $commission minor units: stated, less taken back
 * @property-read CarbonImmutable $funded_at
 * @property-read CarbonImmutable|null $ended_early_at
 * @property-read string|null $ending_reason an EndingReason value
 * @property-read string $tenant_id
 */
final class BillingLenderAdvance extends BillingReadModel
{
    protected $table = 'billing_lender_advances';

    protected $primaryKey = 'advance_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public function amountMoney(): Money
    {
        return Values::money($this->amount, $this->currency);
    }

    public function returnedMoney(): Money
    {
        return Values::money($this->returned, $this->currency);
    }

    public function refundedMoney(): Money
    {
        return Values::money($this->refunded, $this->currency);
    }

    public function commissionMoney(): Money
    {
        return Values::money($this->commission, $this->currency);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['order_ids' => 'array', 'amount' => 'integer', 'returned' => 'integer', 'refunded' => 'integer', 'commission' => 'integer', 'funded_at' => 'immutable_datetime', 'ended_early_at' => 'immutable_datetime'];
    }
}
