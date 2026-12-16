<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

use Brick\Money\Money;
use JoelButcher\Billing\Laravel\Projections\Values;

/**
 * One payment: who took it, how, and where it has got to.
 *
 * @property-read string $payment_id
 * @property-read string|null $order_id
 * @property-read string $provider
 * @property-read string $family a MethodFamily value
 * @property-read string $status a PaymentState value
 * @property-read string|null $disputed_from
 * @property-read non-empty-string $currency
 * @property-read int $amount minor units
 * @property-read string|null $failure_reason the provider's message when the payment failed
 * @property-read int|null $capture_requested minor units of the last capture asked of the provider,
 *                                         or null once a capture has been reported. A capture the
 *                                         provider refused stays here until another is asked for
 *                                         or one lands.
 * @property-read string|null $mandate_reference the provider's reference for the direct-debit
 *                                               mandate the payment is collected under, or null
 *                                               when it has none or it was revoked
 * @property-read string $tenant_id
 */
final class BillingPayment extends BillingReadModel
{
    protected $table = 'billing_payments';

    protected $primaryKey = 'payment_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public function amountMoney(): Money
    {
        return Values::money($this->amount, $this->currency);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'capture_requested' => 'integer'];
    }
}
