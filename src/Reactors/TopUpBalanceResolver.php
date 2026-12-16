<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use Superscript\Monads\Option\Option;

/**
 * Says which customer balance a top-up belongs to: a payment that names no order.
 *
 * Bind one if you take payments onto a customer's balance. Only you know whose payment it was. Name
 * the balance `balance-{customerId}`, or AvailableBalances::balanceOf(), so that the customer's later
 * orders draw on it.
 */
interface TopUpBalanceResolver
{
    /**
     * @return Option<CustomerBalanceId> None when the payment is not a top-up
     */
    public function balanceFor(PaymentId $payment): Option;
}
