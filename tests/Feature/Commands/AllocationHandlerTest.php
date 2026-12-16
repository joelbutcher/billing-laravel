<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Commands;

use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFundingAcrossLines;
use JoelButcher\Billing\Core\Allocation\Command\CloseAllocation;
use JoelButcher\Billing\Core\Allocation\Command\OpenAllocation;
use JoelButcher\Billing\Core\Allocation\Command\ReverseAllocation;

final class AllocationHandlerTest extends CommandTestCase
{
    public function test_an_order_level_allocation_is_opened_allocated_and_reversed(): void
    {
        $allocation = AllocationId::fromString('alloc-ord-1');
        $order = OrderId::fromString('ord-1');
        $source = FundingSourceRef::capturedPayment('pay-1');

        $this->dispatch(
            $allocation,
            new OpenAllocation($allocation, $order, self::gbp('100.00')),
            new AllocateFunding($allocation, $source, self::gbp('120.00'), FundingCapacity::exactly(self::gbp('120.00'))),
            new ReverseAllocation($allocation, $source, ObligationRef::forOrder($order), self::gbp('40.00')),
            new CloseAllocation($allocation),
        );

        self::assertSame([
            'billing.allocation.opened',
            'billing.allocation.recorded',
            'billing.allocation.overpayment_detected',
            'billing.allocation.reversed',
            'billing.allocation.closed',
        ], $this->recordedEvents());
    }

    public function test_a_line_level_allocation_is_split_across_its_lines(): void
    {
        $allocation = AllocationId::fromString('alloc-ord-1');
        $order = OrderId::fromString('ord-1');
        $first = ObligationRef::forLine($order, LineId::fromString('line-1'));
        $second = ObligationRef::forLine($order, LineId::fromString('line-2'));

        $this->dispatch(
            $allocation,
            new OpenAllocation($allocation, $order, self::gbp('100.00'), [
                new AllocatedAmount($first, self::gbp('60.00')),
                new AllocatedAmount($second, self::gbp('40.00')),
            ]),
            new AllocateFundingAcrossLines($allocation, FundingSourceRef::capturedPayment('pay-1'), self::gbp('100.00'), FundingCapacity::exactly(self::gbp('100.00')), [
                new AllocatedAmount($first, self::gbp('60.00')),
                new AllocatedAmount($second, self::gbp('40.00')),
            ]),
        );

        self::assertSame(['billing.allocation.opened', 'billing.allocation.recorded', 'billing.allocation.recorded'], $this->recordedEvents());
    }
}
