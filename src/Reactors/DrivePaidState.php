<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Ordering\Command\MarkPaid;
use JoelButcher\Billing\Core\Ordering\Command\MarkPartiallyPaid;
use JoelButcher\Billing\Core\Ordering\Command\MarkUnpaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceReturned;
use JoelButcher\Billing\Core\Process\Notification\PaymentChargedBack;
use JoelButcher\Billing\Core\Process\Notification\RefundReversalSettled;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocation;
use Psl\Iter;

/**
 * Maps an order's allocated total onto the order: unpaid, partially paid or paid.
 *
 * Paid state comes from allocation, and no saga sets it. This reactor compares the order's
 * `billing_allocations` total with its amount due:
 *
 * - on every `billing.allocation.recorded`, when funding arrives, except for an order in a refund state, which
 *   has nothing left to collect;
 * - after PaymentChargedBack, and after LenderAdvanceReturned for a clawback, once the money taken
 *   back has been reversed;
 * - after RefundReversalSettled, once a refund the provider reversed has put its money back;
 * - on `billing.order.placed` for an order placed with nothing to pay, which it marks paid with zero, since
 *   no allocation will ever be opened for it.
 *
 * It never runs on `billing.allocation.reversed`: a refund reverses allocation too, and recomputing then
 * would move a paid order to partially paid, after which the order refuses its refund states.
 * DriveRefundedState follows refunds and a lender's early endings instead, and calls recompute() when
 * one leaves the order owing.
 *
 * The order is only moved where its lifecycle allows, so a late fact for an order that has since
 * been expired or cancelled changes nothing.
 */
final readonly class DrivePaidState implements Reactor
{
    private const array REFUND_STATES = [OrderState::PartiallyRefunded, OrderState::Refunded];

    public function __construct(
        private OrderStreams $orders,
    ) {}

    public function name(): string
    {
        return 'drive-paid-state';
    }

    public function handles(): array
    {
        return [AllocationRecorded::class, OrderPlaced::class];
    }

    public function react(Message $message): void
    {
        $event = $message->payload();

        if ($event instanceof AllocationRecorded) {
            $order = $event->obligation->order;

            if (! Iter\contains(self::REFUND_STATES, $this->orders->retrieve($order)->state())) {
                $this->recompute($order);
            }

            return;
        }

        if ($event instanceof OrderPlaced && $event->totals->amountDue->isZero()) {
            $this->markSettledAtPlacement(OrderId::fromString(Messages::stream($message)), $event->totals->amountDue);
        }
    }

    public function afterChargeback(PaymentChargedBack $chargedBack): void
    {
        foreach ($chargedBack->orders as $order) {
            $this->recompute($order);
        }
    }

    /**
     * A refund to the lender undid the sale, so it is DriveRefundedState's to count.
     */
    public function afterAdvanceReturned(LenderAdvanceReturned $returned): void
    {
        if ($returned->kind !== AdvanceReturnKind::Clawback) {
            return;
        }

        foreach ($returned->orders as $order) {
            $this->recompute($order);
        }
    }

    /**
     * Marking the order paid again takes what came back out of its refunded total.
     */
    public function afterRefundReversed(RefundReversalSettled $reversed): void
    {
        $this->recompute($reversed->order);
    }

    /**
     * Moves the order to the paid state its allocation says it is in.
     */
    public function recompute(OrderId $id): void
    {
        $allocation = BillingAllocation::query()->where('order_id', $id->toString())->first();

        if ($allocation === null) {
            return;
        }

        // The order is read from its stream, not the read model: a mark issued for an earlier
        // message may not have been projected yet.
        $order = $this->orders->retrieve($id);
        $state = $order->state();
        $due = $order->amountDue()->unwrapOr(null);
        $allocated = $allocation->allocatedMoney();

        if ($due === null) {
            return;
        }

        // An order that already counts exactly what it holds has not moved. Without this, a chargeback
        // on another of an advance's orders would take a partially refunded one out of its refund state.
        if (Iter\contains([OrderState::PartiallyPaid, ...self::REFUND_STATES], $state)) {
            $zero = Money::zero($due->getCurrency());
            $held = $order->funded()->unwrapOr($zero)->minus($order->refunded()->unwrapOr($zero));

            if ($held->isEqualTo($allocated)) {
                return;
            }
        }

        $command = match (true) {
            $allocated->isZero() => Iter\contains([OrderState::Paid, OrderState::PartiallyPaid, OrderState::PartiallyRefunded], $state)
                ? new MarkUnpaid
                : null,
            $allocated->isLessThan($due) => Iter\contains([OrderState::Placed, OrderState::PartiallyPaid, OrderState::Paid, ...self::REFUND_STATES], $state)
                ? new MarkPartiallyPaid($allocated)
                : null,
            default => Iter\contains([OrderState::Placed, OrderState::PartiallyPaid, ...self::REFUND_STATES], $state)
                ? new MarkPaid($allocated)
                : null,
        };

        if ($command !== null) {
            $this->orders->send($id, $command);
        }
    }

    private function markSettledAtPlacement(OrderId $id, Money $zero): void
    {
        if ($this->orders->retrieve($id)->state() === OrderState::Placed) {
            $this->orders->send($id, new MarkPaid($zero));
        }
    }
}
