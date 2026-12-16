<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use Brick\Money\Money;
use Illuminate\Contracts\Container\Container;
use JoelButcher\Billing\Contracts\Financing\AdvanceReturnKind;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Core\Ordering\Command\MarkPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Command\MarkRefunded;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceEndingReturned;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceReturned;
use JoelButcher\Billing\Core\Process\Notification\RefundSettled;
use JoelButcher\Billing\Laravel\Exceptions\UnsplitEarlyEnding;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocation;

/**
 * Moves an order to partially refunded or refunded as its money is given back.
 *
 * It follows three notifications, each raised once the allocation it undoes has been reversed:
 *
 * - **RefundSettled**: a refund was paid out.
 * - **LenderAdvanceReturned**, for a refund to the lender: the sale a lender paid for was undone.
 * - **LenderAdvanceEndingReturned**: the lender ended its agreement early. What undid the sale counts
 *   as refunded first; what the customer owes again then moves the order's paid state.
 *
 * The order keeps its own running total, which this adds to: the order is refunded once the total
 * reaches what it was funded, and partially refunded until then. What counts is what the order's
 * allocation gave back, so a refund of money the order never held changes nothing.
 *
 * An order that was never paid in full has no refund state. Giving money back leaves it owing, so its
 * paid state is recomputed instead.
 *
 * Each listener runs while the effect drain applies the notification, in the same transaction that
 * marks it applied, so the money is counted once.
 */
final readonly class DriveRefundedState
{
    public function __construct(
        private OrderStreams $orders,
        private DrivePaidState $paidState,
        private Container $container,
    ) {}

    public function handle(RefundSettled $settled): void
    {
        $this->giveBack($settled->order, $settled->reversed);
    }

    /**
     * A clawback leaves the sale standing, so it is DrivePaidState's to follow.
     */
    public function afterAdvanceReturned(LenderAdvanceReturned $returned): void
    {
        if ($returned->kind !== AdvanceReturnKind::RefundToLender) {
            return;
        }

        if (count($returned->orders) === 1) {
            $this->giveBack($returned->orders[0], $returned->reversed);

            return;
        }

        foreach ($returned->orders as $order) {
            $this->giveBackWhatIsNoLongerHeld($order);
        }
    }

    /**
     * @throws UnsplitEarlyEnding when the ending undid part of several orders, left the rest owed
     *                            again, and no SplitsEarlyEndings is bound to say which is which
     */
    public function afterEarlyEnding(LenderAdvanceEndingReturned $ending): void
    {
        // Money the lender took that no allocation held was given back by no order.
        $undone = Money::min($ending->undone, $ending->reversed);

        if ($undone->isPositive()) {
            if (count($ending->orders) === 1) {
                $this->giveBack($ending->orders[0], $undone);
            } elseif ($ending->owedAgain->isZero()) {
                foreach ($ending->orders as $order) {
                    $this->giveBackWhatIsNoLongerHeld($order);
                }
            } else {
                $split = $this->splitOf($ending);

                foreach ($ending->orders as $order) {
                    if (isset($split[$order->toString()])) {
                        $this->giveBack($order, $split[$order->toString()]);
                    }
                }
            }
        }

        // Only after the undone part is counted: an order moved to partially paid first would refuse
        // its refund state.
        if ($ending->owedAgain->isPositive()) {
            foreach ($ending->orders as $order) {
                $this->paidState->recompute($order);
            }
        }
    }

    private function giveBack(OrderId $id, Money $amount): void
    {
        if (! $amount->isPositive()) {
            return;
        }

        $order = $this->orders->retrieve($id);
        $state = $order->state();

        if ($state === OrderState::Placed || $state === OrderState::PartiallyPaid) {
            $this->paidState->recompute($id);

            return;
        }

        if ($state !== OrderState::Paid && $state !== OrderState::Completed && $state !== OrderState::PartiallyRefunded) {
            return;
        }

        $zero = Money::zero($amount->getCurrency());
        $funded = $order->funded()->unwrapOr($zero);
        $refunded = Money::min($order->refunded()->unwrapOr($zero)->plus($amount), $funded);

        $this->orders->send($id, $refunded->isEqualTo($funded) ? new MarkRefunded($refunded) : new MarkPartiallyRefunded($refunded));
    }

    /**
     * A return that names several orders has no figure for each: what one gave back is what it was
     * funded, less what its allocation still holds, less what it already counts as refunded.
     */
    private function giveBackWhatIsNoLongerHeld(OrderId $id): void
    {
        $allocation = BillingAllocation::query()->where('order_id', $id->toString())->first();

        if ($allocation === null) {
            return;
        }

        $order = $this->orders->retrieve($id);
        $allocated = $allocation->allocatedMoney();
        $zero = Money::zero($allocated->getCurrency());

        $this->giveBack($id, $order->funded()->unwrapOr($zero)->minus($allocated)->minus($order->refunded()->unwrapOr($zero)));
    }

    /**
     * @return array<string, Money>
     */
    private function splitOf(LenderAdvanceEndingReturned $ending): array
    {
        if (! $this->container->bound(SplitsEarlyEndings::class)) {
            throw UnsplitEarlyEnding::for($ending);
        }

        $split = $this->container->make(SplitsEarlyEndings::class)->undoneByOrder($ending);
        $total = Money::zero($ending->undone->getCurrency());

        foreach ($split as $amount) {
            $total = $total->plus($amount);
        }

        return $total->isEqualTo($ending->undone) ? $split : throw UnsplitEarlyEnding::unbalanced($ending, $total);
    }
}
