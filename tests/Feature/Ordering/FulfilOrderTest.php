<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Ordering;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Laravel\Ordering\CompletionRefused;
use JoelButcher\Billing\Laravel\Ordering\FulfilOrder;
use JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd\EndToEndTestCase;

final class FulfilOrderTest extends EndToEndTestCase
{
    public function test_completing_a_paid_order_records_it_in_the_order_s_workflow_and_closes_its_settlement(): void
    {
        $order = $this->placeOrder();
        $this->payByCard($order, '125.00');
        $workflow = DB::table('billing_processes')->where('process_type', 'order_settlement')->value('correlation_id');

        // Another request's workflow: the completion must still land in the order's own.
        $completed = $this->inBillingContext(fn () => $this->resolve(FulfilOrder::class)->complete($order));
        $this->settle();

        self::assertSame($order, $completed->unwrap());
        $this->assertRecorded('billing.order.completed', static fn (object $event, string $stream, $message): bool => $stream === $order->toString()
            && $message->header('correlation_id') === $workflow);
        self::assertSame(0, DB::table('billing_processes')->where('process_type', 'order_settlement')->whereNull('completed_at')->count());
        $this->assertNoOpenSagas();
    }

    public function test_an_order_that_is_not_paid_is_refused_and_nothing_is_recorded(): void
    {
        $order = $this->placeOrder();

        $refusal = $this->inBillingContext(fn () => $this->resolve(FulfilOrder::class)->complete($order))->unwrapErr();

        self::assertInstanceOf(CompletionRefused::class, $refusal);
        self::assertSame('The order ord-1 is placed, and only a paid order can be completed.', $refusal->reason());
        $this->assertNotRecorded('billing.order.completed');
    }

    public function test_an_order_completed_once_is_refused_the_second_time(): void
    {
        $order = $this->placeOrder();
        $this->payByCard($order, '125.00');
        $this->completeOrder($order);

        $refusal = $this->inBillingContext(fn () => $this->resolve(FulfilOrder::class)->complete($order))->unwrapErr();

        self::assertSame('The order ord-1 is completed, and only a paid order can be completed.', $refusal->reason());
    }

    public function test_an_unknown_order_is_refused(): void
    {
        $refusal = $this->inBillingContext(fn () => $this->resolve(FulfilOrder::class)->complete(OrderId::fromString('ord-404')))->unwrapErr();

        self::assertSame('We could not find the order ord-404.', $refusal->reason());
        $this->assertNotRecorded('billing.order.completed');
    }
}
