<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\EventSourcing;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ports\OrderCorrelations;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Gateways\StreamWorkflows;
use Superscript\Monads\Option\Option;

/**
 * Answers which workflow an order belongs to, from the order's own stream in the current tenant.
 *
 * A balance that pays an order it owed for does so inside the workflow of the new credit. The
 * order's settlement saga listens in the order's workflow, so the fact is stamped with that one.
 */
final readonly class StreamOrderCorrelations implements OrderCorrelations
{
    public function __construct(
        private StreamWorkflows $workflows,
        private TenantContext $tenants,
    ) {}

    public function correlationOf(OrderId $order): Option
    {
        return $this->workflows->correlationOf($this->tenants->current(), $order->toString());
    }
}
