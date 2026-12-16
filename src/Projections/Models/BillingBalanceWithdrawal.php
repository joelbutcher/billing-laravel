<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

use Brick\Money\Money;
use JoelButcher\Billing\Laravel\Projections\Values;

/**
 * Stored credit a customer asked to be paid back: how much, from which balance, and how far it has got.
 * The money leaves the balance when the withdrawal is requested, and returns to it when one fails.
 *
 * @property-read string $withdrawal_id unique within its balance
 * @property-read string $balance_id
 * @property-read non-empty-string $currency
 * @property-read int $amount minor units
 * @property-read string $state a WithdrawalState value
 * @property-read string|null $failure_reason
 * @property-read string $tenant_id
 */
final class BillingBalanceWithdrawal extends BillingReadModel
{
    protected $table = 'billing_balance_withdrawals';

    protected $primaryKey = 'withdrawal_id';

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
        return ['amount' => 'integer'];
    }
}
