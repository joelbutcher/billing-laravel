<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use JoelButcher\Billing\Laravel\Projections\Values;

/**
 * One order: its status, what is due, what allocation has covered and what has been refunded so far.
 *
 * @property-read string $order_id
 * @property-read string $customer_id
 * @property-read non-empty-string $currency
 * @property-read string $status an OrderState value
 * @property-read int $amount_due minor units
 * @property-read int $amount_allocated minor units
 * @property-read int $amount_funded minor units: everything the order has been funded
 * @property-read int $amount_refunded minor units: the part of it given back since
 * @property-read CarbonImmutable|null $payment_deadline_at
 * @property-read CarbonImmutable|null $placed_at
 * @property-read string $tenant_id
 */
final class BillingOrder extends BillingReadModel
{
    protected $table = 'billing_orders';

    protected $primaryKey = 'order_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public function amountDue(): Money
    {
        return Values::money($this->amount_due, $this->currency);
    }

    public function amountAllocated(): Money
    {
        return Values::money($this->amount_allocated, $this->currency);
    }

    public function amountFunded(): Money
    {
        return Values::money($this->amount_funded, $this->currency);
    }

    public function amountRefunded(): Money
    {
        return Values::money($this->amount_refunded, $this->currency);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_due' => 'integer',
            'amount_allocated' => 'integer',
            'amount_funded' => 'integer',
            'amount_refunded' => 'integer',
            'payment_deadline_at' => 'immutable_datetime',
            'placed_at' => 'immutable_datetime',
        ];
    }
}
