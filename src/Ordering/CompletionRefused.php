<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Ordering;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderState;

/**
 * Why an order could not be completed. Nothing was recorded.
 */
final readonly class CompletionRefused
{
    private function __construct(private string $reason) {}

    /** The order has recorded nothing in the current tenant. */
    public static function unknownOrder(OrderId $order): self
    {
        return new self("We could not find the order {$order->toString()}.");
    }

    /**
     * Only a paid order can be completed. An order still being paid, or one that has been
     * refunded, expired, cancelled or already completed, is refused.
     */
    public static function notPaid(OrderId $order, OrderState $state): self
    {
        return new self("The order {$order->toString()} is {$state->value}, and only a paid order can be completed.");
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
