<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use Closure;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\AllocationRepository;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Projections\ProjectionRunner;
use JoelButcher\Billing\Laravel\Tests\TestCase;
use Superscript\Monads\Option\None;

/**
 * Records real streams through the bound repositories, reads them back from the event store and
 * feeds every message to the projection runner, as the relay does.
 */
abstract class ProjectionTestCase extends TestCase
{
    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    protected function recording(Closure $work): mixed
    {
        return $this->resolve(CorrelationContext::class)->within(CorrelationId::fromString('corr-1'), $work);
    }

    /**
     * @return list<Message>
     */
    protected function stream(AggregateRootId $id): array
    {
        return iterator_to_array($this->resolve(MessageRepository::class)->retrieveAll($id), false);
    }

    protected function project(AggregateRootId ...$streams): void
    {
        $runner = $this->resolve(ProjectionRunner::class);

        foreach ($streams as $stream) {
            foreach ($this->stream($stream) as $message) {
                $runner->project($message);
            }
        }
    }

    /**
     * Drafts and places an order with one untaxed line of the given amount.
     */
    protected function placeOrder(string $orderId, string $customerId = 'cus-1', string $amount = '100.00', ?OrderLine $line = null): OrderId
    {
        $id = OrderId::fromString($orderId);
        $line ??= new OrderLine(
            LineId::fromString('line-1'),
            new None,
            'Annual plan',
            1,
            Money::of($amount, 'GBP'),
            [],
            [],
            Money::of($amount, 'GBP'),
        );

        $this->recording(function () use ($id, $customerId, $line): void {
            $order = Order::draft(new DraftOrder($id, CustomerId::fromString($customerId), OrderOrigin::Checkout, Currency::of('GBP')));
            $order->addLine($line);
            $order->place(Instant::of(1_800_000_000));
            $this->resolve(OrderRepository::class)->persist($order);
        });

        return $id;
    }

    /**
     * Opens an allocation for the order and allocates each captured payment to it in turn.
     */
    protected function allocate(OrderId $order, string $obligation, string ...$payments): AllocationId
    {
        $id = AllocationId::fromString('alloc-'.$order->toString());

        $this->recording(function () use ($id, $order, $obligation, $payments): void {
            $allocation = Allocation::open($id, $order, Money::of($obligation, 'GBP'));

            foreach ($payments as $i => $amount) {
                $allocation->allocate(FundingSourceRef::capturedPayment("pay-{$order->toString()}-{$i}"), Money::of($amount, 'GBP'), FundingCapacity::exactly(Money::of($amount, 'GBP')));
            }

            $this->resolve(AllocationRepository::class)->persist($allocation);
        });

        return $id;
    }
}
