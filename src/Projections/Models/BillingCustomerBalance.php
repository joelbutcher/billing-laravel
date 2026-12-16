<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

use Brick\Money\Money;
use JoelButcher\Billing\Laravel\Projections\Values;

/**
 * The internal credit one balance holds in one currency. `customer_id` is read from a balance id of
 * the form `balance-{customerId}`, and is null for a balance named any other way.
 *
 * @property-read int $id
 * @property-read string $balance_id
 * @property-read string|null $customer_id
 * @property-read non-empty-string $currency
 * @property-read int $available minor units
 * @property-read string $tenant_id
 */
final class BillingCustomerBalance extends BillingReadModel
{
    protected $table = 'billing_customer_balances';

    public function availableMoney(): Money
    {
        return Values::money($this->available, $this->currency);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['available' => 'integer'];
    }
}
