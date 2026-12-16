<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Exceptions\UnprojectedPayment;
use JoelButcher\Billing\Laravel\Projections\Values;

/**
 * One refund of a payment: how much, where the money goes, and where the refund has got to.
 *
 * `order_id` is the order the refunded payment funded, read from the payments read model when the
 * refund is requested. It is null when the payment had not been projected by then.
 *
 * @property-read string $refund_id
 * @property-read string $payment_id
 * @property-read string|null $order_id
 * @property-read string|null $line_id the order line the refund reverses, when it reverses one
 * @property-read non-empty-string $currency
 * @property-read int $amount minor units
 * @property-read string $route a RefundDestination value
 * @property-read string $state a RefundState value
 * @property-read string|null $failure_reason the provider's message when the refund failed
 * @property-read CarbonImmutable $requested_at
 * @property-read CarbonImmutable|null $settled_at when the provider reported the refund settled
 * @property-read string $tenant_id
 */
final class BillingRefund extends BillingReadModel
{
    protected $table = 'billing_refunds';

    protected $primaryKey = 'refund_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public function amountMoney(): Money
    {
        return Values::money($this->amount, $this->currency);
    }

    /**
     * What has been refunded of a payment so far, or is on its way: the sum of its refunds in the
     * payment's currency that have neither failed nor been reversed by the provider. A refund still awaiting its outcome counts, so a
     * second refund cannot spend what the first one may yet take.
     *
     * The tenant is named rather than read from the current context, so the answer never depends on
     * which tenant happens to be current.
     *
     * @throws UnprojectedPayment when the payment is not in the payments read model
     */
    public static function refundedSoFar(TenantId $tenant, PaymentId $payment): Money
    {
        $currency = BillingPayment::query()
            ->withoutGlobalScope('billing-tenant')
            ->where('tenant_id', $tenant->toString())
            ->where('payment_id', $payment->value)
            ->value('currency');

        if (! is_string($currency) || $currency === '') {
            throw UnprojectedPayment::for($tenant, $payment);
        }

        $refunded = self::query()
            ->withoutGlobalScope('billing-tenant')
            ->where('tenant_id', $tenant->toString())
            ->where('payment_id', $payment->value)
            ->where('currency', $currency)
            ->whereNotIn('state', [RefundState::Failed->value, RefundState::Reversed->value])
            ->sum('amount');

        return Values::money((int) $refunded, $currency);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'requested_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
        ];
    }
}
