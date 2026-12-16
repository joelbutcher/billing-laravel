<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\ObligationTargetResolver;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocation;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocationSource;
use Psl\Dict;
use Psl\Vec;

/**
 * Answers the sagas' obligation questions from the allocation read model.
 *
 * Answers come back in the order the orders were named, because that order is the priority a
 * multi-order lender advance funds in. Each target carries the order's allocation id, which is
 * where the saga sends its AllocateFunding command. An order with no allocation yet is left out,
 * so the saga gets no usable answer and allocates nothing until one is opened.
 */
final readonly class ObligationTargets implements ObligationTargetResolver
{
    /**
     * @return list<ObligationTarget>
     */
    public function outstanding(OrderId ...$orders): array
    {
        $allocations = $this->allocationsFor($orders);

        return Vec\filter_nulls(Vec\map($orders, static function (OrderId $order) use ($allocations): ?ObligationTarget {
            $allocation = $allocations[$order->value] ?? null;

            return $allocation === null ? null : new ObligationTarget(
                AllocationId::fromString($allocation->allocation_id),
                $order,
                $allocation->outstanding(),
            );
        }));
    }

    /**
     * @param  non-empty-string  $fundingSourceKey
     * @return list<ObligationTarget>
     */
    public function allocatedBy(string $fundingSourceKey, OrderId ...$orders): array
    {
        $allocations = $this->allocationsFor($orders);

        $bySource = BillingAllocationSource::query()
            ->where('source_key', $fundingSourceKey)
            ->whereIn('allocation_id', Vec\map($allocations, static fn (BillingAllocation $a): string => $a->allocation_id))
            ->pluck('allocated', 'allocation_id')
            ->all();

        return Vec\filter_nulls(Vec\map($orders, static function (OrderId $order) use ($allocations, $bySource): ?ObligationTarget {
            $allocation = $allocations[$order->value] ?? null;

            if ($allocation === null) {
                return null;
            }

            $allocated = $bySource[$allocation->allocation_id] ?? 0;

            return new ObligationTarget(
                AllocationId::fromString($allocation->allocation_id),
                $order,
                Values::money(max(0, is_numeric($allocated) ? (int) $allocated : 0), $allocation->currency),
            );
        }));
    }

    /**
     * @param  array<OrderId>  $orders
     * @return array<string, BillingAllocation> keyed by order id
     */
    private function allocationsFor(array $orders): array
    {
        $rows = BillingAllocation::query()
            ->whereIn('order_id', Vec\map($orders, static fn (OrderId $order): string => $order->value))
            ->get()
            ->all();

        return Dict\reindex($rows, static fn (BillingAllocation $row): string => $row->order_id);
    }
}
