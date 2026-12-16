<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Reactors;

use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocation;

final class OpenAllocationsTest extends ReactorTestCase
{
    public function test_a_placed_order_opens_its_allocation_once(): void
    {
        $order = $this->draft('ord-1');
        $this->place($order);
        $this->settle();

        $this->redeliverEverything();
        $this->settle();

        self::assertSame(['billing.allocation.opened'], $this->eventsOn('alloc-ord-1'));

        $allocation = BillingAllocation::query()->findOrFail('alloc-ord-1');
        self::assertSame('ord-1', $allocation->order_id);
        self::assertSame(10000, $allocation->obligation);
    }

    public function test_a_draft_that_is_never_placed_opens_nothing(): void
    {
        $this->draft('ord-1');
        $this->settle();

        self::assertSame([], $this->eventsOn('alloc-ord-1'));
    }
}
