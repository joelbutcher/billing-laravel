<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\ObligationTargetResolver;
use JoelButcher\Billing\Laravel\Projections\ObligationTargets;
use Psl\Vec;

final class ObligationTargetsTest extends ProjectionTestCase
{
    public function test_it_is_the_bound_resolver(): void
    {
        self::assertInstanceOf(ObligationTargets::class, $this->resolve(ObligationTargetResolver::class));
    }

    public function test_targets_come_back_in_the_order_asked(): void
    {
        [$first, $second, $third] = $this->threeAllocatedOrders();

        $targets = $this->resolve(ObligationTargetResolver::class)->outstanding($second, $first, $third);

        self::assertSame(
            [$second->value, $first->value, $third->value],
            array_map(static fn (ObligationTarget $t): string => $t->order->value, $targets),
        );
    }

    public function test_each_target_carries_the_order_s_allocation_id(): void
    {
        [$first, $second, $third] = $this->threeAllocatedOrders();

        $targets = $this->resolve(ObligationTargetResolver::class)->outstanding($first, $second, $third);

        self::assertSame(
            ['alloc-ord-1', 'alloc-ord-2', 'alloc-ord-3'],
            Vec\map($targets, static fn (ObligationTarget $t): string => $t->allocation->value),
        );
    }

    public function test_outstanding_is_the_obligation_less_what_is_allocated(): void
    {
        [$first] = $this->threeAllocatedOrders();

        $targets = $this->resolve(ObligationTargetResolver::class)->outstanding($first);

        self::assertCount(1, $targets);
        self::assertTrue($targets[0]->amount->isEqualTo(Money::of('60.00', 'GBP')));
    }

    public function test_allocated_by_answers_what_one_source_put_on_each_order(): void
    {
        [$first, $second] = $this->threeAllocatedOrders();

        $targets = $this->resolve(ObligationTargetResolver::class)->allocatedBy('captured_payment:pay-ord-1-0', $second, $first);

        self::assertSame(['ord-2', 'ord-1'], Vec\map($targets, static fn (ObligationTarget $t): string => $t->order->value));
        self::assertTrue($targets[0]->amount->isZero());
        self::assertTrue($targets[1]->amount->isEqualTo(Money::of('40.00', 'GBP')));
    }

    public function test_an_order_with_no_allocation_is_left_out(): void
    {
        [$first] = $this->threeAllocatedOrders();

        $targets = $this->resolve(ObligationTargetResolver::class)->outstanding(OrderId::fromString('ord-unknown'), $first);

        self::assertSame(['ord-1'], Vec\map($targets, static fn (ObligationTarget $t): string => $t->order->value));
    }

    /**
     * @return array{OrderId, OrderId, OrderId}
     */
    private function threeAllocatedOrders(): array
    {
        $orders = [];
        $allocations = [];

        foreach (['ord-1' => ['40.00'], 'ord-2' => ['10.00', '15.00'], 'ord-3' => []] as $id => $payments) {
            $orders[] = $order = $this->placeOrder($id);
            $allocations[] = $this->allocate($order, '100.00', ...$payments);
        }

        $this->project(...$allocations);

        return [$orders[0], $orders[1], $orders[2]];
    }
}
