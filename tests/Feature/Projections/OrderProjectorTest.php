<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdded;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrderLine;
use Superscript\Monads\Option\None;

final class OrderProjectorTest extends ProjectionTestCase
{
    public function test_a_placed_order_with_a_taxed_line_is_projected(): void
    {
        $line = new OrderLine(
            LineId::fromString('line-1'),
            new None,
            'Annual plan',
            1,
            Money::of('112.00', 'GBP'),
            [],
            [new TaxLine('LEVY', 'Levy', TaxTreatment::Inclusive, Money::of('12.00', 'GBP'))],
            Money::of('112.00', 'GBP'),
        );
        $order = $this->placeOrder('ord-1', customerId: 'cus-9', line: $line);
        $this->project($order);

        $row = BillingOrder::query()->findOrFail('ord-1');
        self::assertSame('cus-9', $row->customer_id);
        self::assertSame('GBP', $row->currency);
        self::assertSame(OrderState::Placed->value, $row->status);
        self::assertSame(11_200, $row->amount_due);
        self::assertSame(0, $row->amount_allocated);
        self::assertSame(1_800_000_000, $row->placed_at?->getTimestamp());
        self::assertTrue($row->amountDue()->isEqualTo(Money::of('112.00', 'GBP')));

        $added = $this->stream($order)[1]->payload();
        self::assertInstanceOf(OrderLineAdded::class, $added);

        $projected = BillingOrderLine::query()->where('order_id', 'ord-1')->sole();
        self::assertSame('line-1', $projected->line_id);
        self::assertSame('Annual plan', $projected->description);
        self::assertSame(1, $projected->quantity);
        self::assertSame(11_200, $projected->unit_price);
        self::assertSame('LEVY', $projected->tax_code);
        self::assertSame($added->line->taxTotal()->getMinorAmount()->toInt(), $projected->tax_amount);
        self::assertSame(1_200, $projected->tax_amount);
        self::assertSame(10_000, $projected->net);
        self::assertSame(11_200, $projected->gross);
    }

    public function test_paid_state_and_the_payment_deadline_follow_the_order(): void
    {
        $order = $this->placeOrder('ord-2');

        $this->recording(function () use ($order): void {
            $orders = $this->resolve(OrderRepository::class);
            $root = $orders->retrieve($order);
            self::assertInstanceOf(Order::class, $root);
            $root->setPaymentDeadline(DeadlineId::fromString('dl-1'), Instant::of(1_800_600_000));
            $root->markPartiallyPaid(Money::of('40.00', 'GBP'));
            $root->markPaid(Money::of('100.00', 'GBP'));
            $orders->persist($root);
        });
        $this->project($order);

        $row = BillingOrder::query()->findOrFail('ord-2');
        self::assertSame(OrderState::Paid->value, $row->status);
        self::assertSame(10_000, $row->amount_allocated);
        self::assertSame(10_000, $row->amount_funded);
        self::assertSame(0, $row->amount_refunded);
        self::assertSame(1_800_600_000, $row->payment_deadline_at?->getTimestamp());
    }
}
