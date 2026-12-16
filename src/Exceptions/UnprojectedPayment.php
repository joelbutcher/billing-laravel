<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use RuntimeException;

/**
 * Thrown when a question about a payment is asked of the read models before the payment has been
 * projected, or about a payment the tenant never took.
 *
 * Only a projected payment says which currency its refunds are in, so a refund total cannot be
 * given for one that is not there. Ask once the payment has been captured and relayed.
 */
final class UnprojectedPayment extends RuntimeException implements BillingException
{
    public static function for(TenantId $tenant, PaymentId $payment): self
    {
        return new self("The payment \"{$payment->toString()}\" has not been projected for the tenant \"{$tenant->toString()}\".");
    }
}
