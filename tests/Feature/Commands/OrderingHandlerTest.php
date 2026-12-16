<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Commands;

use Brick\Money\Currency;
use DomainException;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Core\Ordering\Command\AddOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\AdjustOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\ApplyDiscount;
use JoelButcher\Billing\Core\Ordering\Command\CancelOrder;
use JoelButcher\Billing\Core\Ordering\Command\CompleteOrder;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Ordering\Command\MarkPaid;
use JoelButcher\Billing\Core\Ordering\Command\MarkPartiallyPaid;
use JoelButcher\Billing\Core\Ordering\Command\MarkPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Command\MarkRefunded;
use JoelButcher\Billing\Core\Ordering\Command\MarkUnpaid;
use JoelButcher\Billing\Core\Ordering\Command\PlaceOrder;
use JoelButcher\Billing\Core\Ordering\Command\RemoveOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\ResumeSettlement;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Core\Ordering\Command\SuspendSettlement;
use Superscript\Monads\Option\None;

final class OrderingHandlerTest extends CommandTestCase
{
    private OrderId $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->order = OrderId::fromString('ord-1');
    }

    public function test_drafting_and_editing_lines_records_each_change(): void
    {
        $this->dispatch(
            $this->order,
            $this->draft(),
            new AddOrderLine(self::line('line-1', '100.00')),
            new AddOrderLine(self::line('line-2', '20.00')),
            new AdjustOrderLine(self::line('line-1', '90.00')),
            new RemoveOrderLine(LineId::fromString('line-2')),
            new ApplyDiscount(new DiscountSnapshot(new None, 'Welcome', DiscountKind::Fixed, self::gbp('10.00'))),
        );

        self::assertSame([
            'billing.order.drafted',
            'billing.order.line_added',
            'billing.order.line_added',
            'billing.order.line_adjusted',
            'billing.order.line_removed',
            'billing.order.discount_applied',
        ], $this->recordedEvents());
    }

    public function test_settlement_commands_record_their_events(): void
    {
        $this->placed();

        $this->dispatch(
            $this->order,
            new SetPaymentDeadline(DeadlineId::fromString('deadline-1'), self::at(7 * 86_400)),
            new SuspendSettlement,
            new ResumeSettlement,
            new ExpireOrder(self::at(8 * 86_400)),
        );

        self::assertSame([
            'billing.order.payment_deadline_set',
            'billing.order.settlement_suspended',
            'billing.order.settlement_resumed',
            'billing.order.expired',
        ], array_slice($this->recordedEvents(), 3));
    }

    public function test_paid_and_refunded_state_commands_record_their_events(): void
    {
        $this->placed();

        $this->dispatch(
            $this->order,
            new MarkPartiallyPaid(self::gbp('40.00')),
            new MarkUnpaid,
            new MarkPaid(self::gbp('100.00')),
            new MarkPartiallyRefunded(self::gbp('30.00')),
            new MarkRefunded(self::gbp('100.00')),
        );

        self::assertSame([
            'billing.order.marked_partially_paid',
            'billing.order.marked_unpaid',
            'billing.order.marked_paid',
            'billing.order.marked_partially_refunded',
            'billing.order.marked_refunded',
        ], array_slice($this->recordedEvents(), 3));
    }

    public function test_completing_and_cancelling_record_their_events(): void
    {
        $this->placed();
        $this->dispatch($this->order, new MarkPaid(self::gbp('100.00')), new CompleteOrder);

        $other = OrderId::fromString('ord-2');
        $this->dispatch($other, new DraftOrder($other, CustomerId::fromString('cus-1'), OrderOrigin::Checkout, Currency::of('GBP')), new CancelOrder);

        self::assertSame(['billing.order.marked_paid', 'billing.order.completed'], array_slice($this->recordedEvents('ord-1'), 3));
        self::assertSame(['billing.order.drafted', 'billing.order.cancelled'], $this->recordedEvents('ord-2'));
    }

    public function test_a_refused_command_records_nothing(): void
    {
        $this->placed();
        $before = DB::table('billing_events')->count();

        try {
            $this->dispatch($this->order, new AddOrderLine(self::line('line-9', '5.00')));
            self::fail('Adding a line to a placed order was accepted.');
        } catch (DomainException $e) {
            self::assertStringContainsString('lines are frozen once placed', $e->getMessage());
        }

        self::assertSame($before, DB::table('billing_events')->count());
        self::assertSame($before, DB::table('billing_message_outbox')->count());
    }

    private function placed(): void
    {
        $this->dispatch($this->order, $this->draft(), new AddOrderLine(self::line('line-1', '100.00')), new PlaceOrder(self::at(0)));
    }

    private function draft(): DraftOrder
    {
        return new DraftOrder($this->order, CustomerId::fromString('cus-1'), OrderOrigin::Checkout, Currency::of('GBP'));
    }

    private static function line(string $id, string $amount): OrderLine
    {
        return new OrderLine(LineId::fromString($id), new None, 'Annual plan', 1, self::gbp($amount), [], [], self::gbp($amount));
    }
}
