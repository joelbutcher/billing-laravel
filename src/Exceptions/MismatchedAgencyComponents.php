<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use Brick\Money\Money;
use LogicException;

/**
 * Thrown when an AgencyComponentsResolver splits an order into components that do not add up
 * to what the order was placed for. The placement debits the components' total to
 * `accounts_receivable`, so a mismatch would book a receivable the customer does not owe.
 */
final class MismatchedAgencyComponents extends LogicException implements BillingException
{
    public static function for(string $orderId, Money $due, Money $components): self
    {
        return new self("Order {$orderId} was placed for {$due}, but its agency components add up to {$components}.");
    }
}
