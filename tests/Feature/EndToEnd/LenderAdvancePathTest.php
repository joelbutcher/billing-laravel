<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Core\Financing\Command\EndLenderAdvanceEarly;
use JoelButcher\Billing\Core\Financing\Command\RecordAdvanceClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordCommissionClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordLenderCommission;
use JoelButcher\Billing\Core\Financing\Command\RefundAdvanceToLender;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceEndingReturned;
use JoelButcher\Billing\Laravel\Exceptions\UnsplitEarlyEnding;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocationSource;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerEntry;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLenderAdvance;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Reactors\SplitsEarlyEndings;

/**
 * A lender pays for orders, and later takes money back, as an application tells the core about it.
 */
final class LenderAdvancePathTest extends EndToEndTestCase
{
    public function test_an_advance_pays_the_order(): void
    {
        $order = $this->placeOrder();

        $advance = $this->fundAdvance('125.00', $order);

        $this->assertOrder($order, OrderState::Paid, allocated: 12_500, funded: 12_500, refunded: 0);
        self::assertSame([], $this->card->gateway()->charges());
        $this->assertNoOpenSagas();

        $row = BillingLenderAdvance::query()->findOrFail($advance->toString());
        self::assertSame(['ord-1'], $row->order_ids);
        self::assertTrue($row->amountMoney()->isEqualTo(Money::of('125.00', 'GBP')));
    }

    public function test_a_deposit_and_an_advance_pay_the_order_from_two_sources(): void
    {
        $order = $this->placeOrder();
        $this->payByCard($order, '12.50');
        $this->assertNotRecorded('billing.order.marked_paid');

        $this->fundAdvance('112.50', $order);

        $this->assertOrder($order, OrderState::Paid, allocated: 12_500, funded: 12_500, refunded: 0);
        self::assertSame([1_250, 11_250], BillingAllocationSource::query()->orderBy('id')->pluck('allocated')->all());
        $this->assertNoOpenSagas();
    }

    public function test_commission_is_posted_and_taken_back(): void
    {
        $advance = $this->fundAdvance('125.00', $this->placeOrder());

        $this->onAdvance($advance, new RecordLenderCommission($advance, TransactionId::fromString('txn-commission-1'), Money::of('9.00', 'GBP'), self::lenderRef('commission', 'com_1'), $this->now()));
        $this->onAdvance($advance, new RecordCommissionClawback($advance, TransactionId::fromString('txn-commission-2'), Money::of('4.00', 'GBP'), self::lenderRef('commission_clawback', 'com_2'), $this->now()));

        self::assertTrue(BillingLenderAdvance::query()->findOrFail($advance->toString())->commissionMoney()->isEqualTo(Money::of('5.00', 'GBP')));
        $this->assertPosted('txn-advance-1', 'txn-commission-1', 'txn-commission-2');
    }

    public function test_a_clawback_leaves_the_order_owing_again(): void
    {
        $order = $this->placeOrder();
        $this->payByCard($order, '12.50');
        $advance = $this->fundAdvance('112.50', $order);

        $this->onAdvance($advance, $this->clawback($advance, '112.50'));

        $this->assertOrder($order, OrderState::PartiallyPaid, allocated: 1_250, funded: 1_250, refunded: 0);
        self::assertSame(11_250, BillingLenderAdvance::query()->findOrFail($advance->toString())->returned);
        self::assertSame(0, BillingLenderAdvance::query()->findOrFail($advance->toString())->refunded);
        self::assertSame(1, BillingLedgerEntry::query()->where('source', 'transaction:txn-clawback-1')->count());
    }

    public function test_a_refund_to_the_lender_refunds_the_order(): void
    {
        $order = $this->placeOrder();
        $advance = $this->fundAdvance('125.00', $order);

        $this->onAdvance($advance, $this->refundToLender($advance, '25.00', 'ref_1'));
        $this->assertOrder($order, OrderState::PartiallyRefunded, allocated: 10_000, funded: 12_500, refunded: 2_500);

        $this->onAdvance($advance, $this->refundToLender($advance, '100.00', 'ref_2'));
        $this->assertOrder($order, OrderState::Refunded, allocated: 0, funded: 12_500, refunded: 12_500);
        self::assertSame(12_500, BillingLenderAdvance::query()->findOrFail($advance->toString())->refunded);
        $this->assertPosted('txn-advance-1', 'txn-ref_1', 'txn-ref_2');
    }

    public function test_a_refund_across_several_orders_is_counted_on_the_orders_it_came_from(): void
    {
        $first = $this->placeOrder('ord-1');
        $second = $this->placeOrder('ord-2');
        $advance = $this->fundAdvance('250.00', $first, $second);

        $this->onAdvance($advance, $this->refundToLender($advance, '150.00', 'ref_1'));

        $refunded = [];
        foreach (BillingOrder::query()->orderBy('order_id')->get() as $row) {
            self::assertSame(12_500, $row->amount_funded);
            self::assertSame($row->amount_funded - $row->amount_allocated, $row->amount_refunded);
            $refunded[] = $row->amount_refunded;
        }
        self::assertSame(15_000, array_sum($refunded));
        self::assertContains(12_500, $refunded);
    }

    public function test_a_clawback_on_one_order_leaves_another_s_refund_state_alone(): void
    {
        $first = $this->placeOrder('ord-1');
        $second = $this->placeOrder('ord-2');
        $advance = $this->fundAdvance('250.00', $first, $second);
        $this->onAdvance($advance, $this->refundToLender($advance, '25.00', 'ref_1'));
        $touched = BillingOrder::query()->where('status', OrderState::PartiallyRefunded->value)->sole()->order_id;

        $this->onAdvance($advance, $this->clawback($advance, '50.00'));

        $held = BillingOrder::query()->get()->sum('amount_allocated');
        self::assertSame(17_500, $held);
        $untouched = BillingOrder::query()->where('order_id', '!=', $touched)->sole();
        self::assertSame(
            $untouched->amount_allocated === 12_500 ? OrderState::Paid->value : OrderState::PartiallyPaid->value,
            $untouched->status,
        );
    }

    public function test_an_early_ending_refunds_what_it_undid_and_leaves_the_rest_owing(): void
    {
        $order = $this->placeOrder();
        $advance = $this->fundAdvance('125.00', $order);

        $this->onAdvance($advance, $this->ending($advance, taken: '125.00', undone: '75.00', owedAgain: '50.00'));

        $row = BillingLenderAdvance::query()->findOrFail($advance->toString());
        self::assertSame(12_500, $row->returned);
        self::assertSame(7_500, $row->refunded);
        self::assertSame('cancelled', $row->ending_reason);
        self::assertNotNull($row->ended_early_at);
        $this->assertRecorded('billing.order.marked_partially_refunded');
        $this->assertOrder($order, OrderState::Placed, allocated: 0, funded: 12_500, refunded: 7_500);
        $this->assertPosted('txn-advance-1', 'txn-ending-refund', 'txn-ending-clawback');
    }

    public function test_an_early_ending_that_undid_everything_posts_one_transaction(): void
    {
        $order = $this->placeOrder();
        $advance = $this->fundAdvance('125.00', $order);

        $this->onAdvance($advance, $this->ending($advance, taken: '125.00', undone: '125.00', owedAgain: '0.00'));

        $this->assertOrder($order, OrderState::Refunded, allocated: 0, funded: 12_500, refunded: 12_500);
        $this->assertPosted('txn-advance-1', 'txn-ending-refund');
    }

    public function test_an_early_ending_of_several_orders_needs_to_be_told_which_sale_it_undid(): void
    {
        $first = $this->placeOrder('ord-1');
        $second = $this->placeOrder('ord-2');
        $advance = $this->fundAdvance('250.00', $first, $second);

        $this->expectException(UnsplitEarlyEnding::class);

        $this->onAdvance($advance, $this->ending($advance, taken: '250.00', undone: '125.00', owedAgain: '125.00'));
    }

    public function test_the_bound_split_says_which_sale_an_early_ending_undid(): void
    {
        $this->application()->instance(SplitsEarlyEndings::class, new class implements SplitsEarlyEndings
        {
            public function undoneByOrder(LenderAdvanceEndingReturned $ending): array
            {
                return ['ord-2' => $ending->undone];
            }
        });
        $first = $this->placeOrder('ord-1');
        $second = $this->placeOrder('ord-2');
        $advance = $this->fundAdvance('250.00', $first, $second);

        $this->onAdvance($advance, $this->ending($advance, taken: '250.00', undone: '125.00', owedAgain: '125.00'));

        $this->assertOrder($first, OrderState::Placed, allocated: 0, funded: 12_500, refunded: 0);
        $this->assertOrder($second, OrderState::Refunded, allocated: 0, funded: 12_500, refunded: 12_500);
    }

    private function clawback(LenderAdvanceId $advance, string $amount): RecordAdvanceClawback
    {
        return new RecordAdvanceClawback($advance, TransactionId::fromString('txn-clawback-1'), Money::of($amount, 'GBP'), self::lenderRef('clawback', 'claw_1'), $this->now());
    }

    /**
     * @param  non-empty-string  $reference
     */
    private function refundToLender(LenderAdvanceId $advance, string $amount, string $reference): RefundAdvanceToLender
    {
        return new RefundAdvanceToLender($advance, TransactionId::fromString('txn-'.$reference), Money::of($amount, 'GBP'), [], self::lenderRef('refund', $reference), $this->now());
    }

    private function ending(LenderAdvanceId $advance, string $taken, string $undone, string $owedAgain): EndLenderAdvanceEarly
    {
        return new EndLenderAdvanceEarly(
            $advance,
            TransactionId::fromString('txn-ending-refund'),
            TransactionId::fromString('txn-ending-clawback'),
            Money::of($taken, 'GBP'),
            Money::of($undone, 'GBP'),
            Money::of($owedAgain, 'GBP'),
            [],
            self::lenderRef('ending', 'end_1'),
            EndingReason::cancelled(),
            $this->now(),
        );
    }

    private function assertOrder(OrderId $order, OrderState $state, int $allocated, int $funded, int $refunded): void
    {
        $row = BillingOrder::query()->findOrFail($order->toString());

        self::assertSame(
            [$state->value, $allocated, $funded, $refunded],
            [$row->status, $row->amount_allocated, $row->amount_funded, $row->amount_refunded],
        );
    }

    private function assertPosted(string ...$transactions): void
    {
        self::assertEqualsCanonicalizing(
            array_map(static fn (string $id): string => 'transaction:'.$id, $transactions),
            BillingLedgerEntry::query()->where('source', 'like', 'transaction:%')->pluck('source')->all(),
        );
    }
}
