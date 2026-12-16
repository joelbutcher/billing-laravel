<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands\Handlers;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Core\Ordering\Command\AddOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\AdjustOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\ApplyDiscount;
use JoelButcher\Billing\Core\Ordering\Command\CancelOrder;
use JoelButcher\Billing\Core\Ordering\Command\CompleteOrder;
use JoelButcher\Billing\Core\Ordering\Command\CreditOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Ordering\Command\MarkPaid;
use JoelButcher\Billing\Core\Ordering\Command\MarkPartiallyPaid;
use JoelButcher\Billing\Core\Ordering\Command\MarkPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Command\MarkRefunded;
use JoelButcher\Billing\Core\Ordering\Command\MarkUnpaid;
use JoelButcher\Billing\Core\Ordering\Command\PlaceOrder;
use JoelButcher\Billing\Core\Ordering\Command\RecordLineCredit;
use JoelButcher\Billing\Core\Ordering\Command\RemoveOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\ResumeSettlement;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Core\Ordering\Command\SuspendSettlement;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Laravel\Commands\Addressing;
use JoelButcher\Billing\Laravel\Commands\CommandHandler;
use JoelButcher\Billing\Laravel\Exceptions\UnhandledCommand;

/**
 * Applies the Ordering commands to order streams. `DraftOrder` creates the stream; every other
 * command retrieves the order, calls the method it names and persists the result.
 */
final readonly class OrderingHandler implements CommandHandler
{
    public function __construct(private OrderRepository $orders) {}

    public function target(): string
    {
        return OrderId::class;
    }

    public function handles(): array
    {
        return [
            DraftOrder::class,
            AddOrderLine::class,
            AdjustOrderLine::class,
            RemoveOrderLine::class,
            CreditOrderLine::class,
            RecordLineCredit::class,
            ApplyDiscount::class,
            PlaceOrder::class,
            SetPaymentDeadline::class,
            ExpireOrder::class,
            SuspendSettlement::class,
            ResumeSettlement::class,
            CancelOrder::class,
            MarkPartiallyPaid::class,
            MarkPaid::class,
            MarkUnpaid::class,
            MarkPartiallyRefunded::class,
            MarkRefunded::class,
            CompleteOrder::class,
        ];
    }

    public function handle(AggregateRootId $target, object $command, ?string $effectKey = null): void
    {
        if ($command instanceof DraftOrder) {
            Addressing::assertSame($target, $command->orderId, $command);
            $this->orders->persist(Order::draft($command));

            return;
        }

        $order = $this->orders->retrieve($target);

        match (true) {
            $command instanceof AddOrderLine => $order->addLine($command->line),
            $command instanceof AdjustOrderLine => $order->adjustLine($command->line),
            $command instanceof RemoveOrderLine => $order->removeLine($command->lineId),
            $command instanceof CreditOrderLine => $order->creditLine($command->lineId, $command->position, $command->net, $command->taxes, $command->description),
            $command instanceof RecordLineCredit => $order->recordLineCredit($command->lineId, $command->net, $command->taxes, $command->relievedBy),
            $command instanceof ApplyDiscount => $order->applyDiscount($command->discount),
            $command instanceof PlaceOrder => $order->place($command->placedAt),
            $command instanceof SetPaymentDeadline => $order->setPaymentDeadline($command->deadlineId, $command->deadlineAt),
            $command instanceof ExpireOrder => $order->expire($command->expiredAt),
            $command instanceof SuspendSettlement => $order->suspendSettlement(),
            $command instanceof ResumeSettlement => $order->resumeSettlement(),
            $command instanceof CancelOrder => $order->cancel(),
            $command instanceof MarkPartiallyPaid => $order->markPartiallyPaid($command->amountAllocated),
            $command instanceof MarkPaid => $order->markPaid($command->amountAllocated),
            $command instanceof MarkUnpaid => $order->markUnpaid(),
            $command instanceof MarkPartiallyRefunded => $order->markPartiallyRefunded($command->amountRefunded),
            $command instanceof MarkRefunded => $order->markRefunded($command->amountRefunded),
            $command instanceof CompleteOrder => $order->complete(),
            default => throw UnhandledCommand::for($command::class, $target::class),
        };

        $this->orders->persist($order);
    }
}
