<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Ordering;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Core\Ordering\Command\CompleteOrder;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Gateways\StreamWorkflows;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Completes a paid order once you have fulfilled it, in the order's own workflow.
 *
 * Completing is what lets the order's `order_settlement` saga finish. Until an order is completed,
 * refunded, expired or cancelled, its settlement keeps following payments that name the order, so
 * that a customer who pays again after a chargeback or a clawback settles it. Complete an order when
 * nothing more can happen to its money that you would want settled again: when the goods have
 * shipped, or the keys have been sent.
 *
 * ```php
 * $fulfil->complete($orderId)->match(
 *     err: fn (CompletionRefused $refusal) => report($refusal->reason()),
 *     ok: fn (OrderId $order) => null,
 * );
 * ```
 *
 * Dispatching `CompleteOrder` through the CommandBus yourself works too, but only inside the
 * workflow the order was placed in: a completion recorded under another correlation never reaches
 * the settlement saga, which then stays open.
 */
final readonly class FulfilOrder
{
    public function __construct(
        private CommandBus $commands,
        private OrderRepository $orders,
        private StreamWorkflows $workflows,
        private TenantContext $tenants,
        private CorrelationContext $correlations,
    ) {}

    /**
     * Completes the order, in the current tenant.
     *
     * An order that has recorded nothing in the tenant, or that is not paid, is refused, and nothing
     * is recorded. An order that stops being paid between the check and the completion, because a
     * chargeback lands at that moment, throws the core's refusal instead.
     *
     * @return Result<OrderId, CompletionRefused>
     */
    public function complete(OrderId $order): Result
    {
        return $this->workflows->correlationOf($this->tenants->current(), $order->toString())->mapOrElse(
            static fn (): Result => Err(CompletionRefused::unknownOrder($order)),
            fn (CorrelationId $workflow): Result => $this->correlations->within(
                $workflow,
                fn (): Result => $this->completeWithin($order),
            ),
        );
    }

    /**
     * @return Result<OrderId, CompletionRefused>
     */
    private function completeWithin(OrderId $order): Result
    {
        /** @var Order $aggregate */
        $aggregate = $this->orders->retrieve($order);

        if ($aggregate->state() !== OrderState::Paid) {
            return Err(CompletionRefused::notPaid($order, $aggregate->state()));
        }

        $this->commands->dispatch(AddressedCommand::of($order, new CompleteOrder));

        return Ok($order);
    }
}
