<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

/**
 * A balance whose new credit pays what it still owes for orders before any of it can be spent. A balance
 * with no row does not settle shortfalls.
 *
 * @property-read string $balance_id
 * @property-read string $tenant_id
 */
final class BillingShortfallSettlingBalance extends BillingReadModel
{
    protected $table = 'billing_shortfall_settling_balances';

    protected $primaryKey = 'balance_id';

    protected $keyType = 'string';

    public $incrementing = false;
}
