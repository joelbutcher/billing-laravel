<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationRepository;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocation;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocationSource;

final class AllocationProjectorTest extends ProjectionTestCase
{
    public function test_allocations_are_totalled_per_order_and_per_source(): void
    {
        $order = $this->placeOrder('ord-1');
        $allocation = $this->allocate($order, '100.00', '30.00', '50.00');
        $this->project($allocation);

        $row = BillingAllocation::query()->findOrFail('alloc-ord-1');
        self::assertSame('ord-1', $row->order_id);
        self::assertSame(10_000, $row->obligation);
        self::assertSame(8_000, $row->allocated);
        self::assertSame('GBP', $row->currency);

        self::assertSame(
            ['captured_payment:pay-ord-1-0' => 3_000, 'captured_payment:pay-ord-1-1' => 5_000],
            BillingAllocationSource::query()->where('allocation_id', 'alloc-ord-1')->orderBy('source_key')->pluck('allocated', 'source_key')->all(),
        );
    }

    public function test_a_reversal_takes_the_money_back_off_both_totals(): void
    {
        $order = $this->placeOrder('ord-2');
        $allocation = $this->allocate($order, '100.00', '30.00');

        $this->recording(function () use ($allocation, $order): void {
            $repository = $this->resolve(AllocationRepository::class);
            $root = $repository->retrieve($allocation);
            self::assertInstanceOf(Allocation::class, $root);
            $root->reverse(FundingSourceRef::capturedPayment('pay-ord-2-0'), ObligationRef::forOrder($order), Money::of('10.00', 'GBP'));
            $repository->persist($root);
        });
        $this->project($allocation);

        self::assertSame(2_000, BillingAllocation::query()->findOrFail('alloc-ord-2')->allocated);
        self::assertSame(2_000, BillingAllocationSource::query()->where('source_key', 'captured_payment:pay-ord-2-0')->value('allocated'));
    }

    public function test_an_overpayment_allocates_only_up_to_the_obligation(): void
    {
        $order = $this->placeOrder('ord-3');
        $allocation = $this->allocate($order, '100.00', '120.00');
        $this->project($allocation);

        self::assertSame(10_000, BillingAllocation::query()->findOrFail('alloc-ord-3')->allocated);
    }
}
