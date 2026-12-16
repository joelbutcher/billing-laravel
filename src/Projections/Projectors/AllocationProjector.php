<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Projectors;

use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOpened;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocation;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocationSource;
use JoelButcher\Billing\Laravel\Projections\Projector;
use JoelButcher\Billing\Laravel\Projections\Values;

/**
 * Keeps `billing_allocations` and `billing_allocation_sources`: each order's obligation, how much
 * funding covers it, and how much each funding source put there. ObligationTargets answers the
 * sagas from these rows.
 */
final readonly class AllocationProjector implements Projector
{
    public function __construct(
        private TenantContext $tenants,
    ) {}

    public function name(): string
    {
        return 'allocations';
    }

    public function handles(): array
    {
        return [AllocationOpened::class, AllocationRecorded::class, AllocationReversed::class];
    }

    public function project(Message $message): void
    {
        $allocation = Messages::stream($message);
        $event = $message->payload();

        match (true) {
            $event instanceof AllocationOpened => BillingAllocation::query()->insert([
                'allocation_id' => $allocation,
                'order_id' => $event->order->value,
                'currency' => $event->obligationTotal->getCurrency()->getCurrencyCode(),
                'obligation' => Values::minor($event->obligationTotal),
                'allocated' => 0,
                'tenant_id' => $this->tenants->current()->toString(),
            ]),
            $event instanceof AllocationRecorded => $this->move($allocation, $event->source, $event->amount),
            $event instanceof AllocationReversed => $this->move($allocation, $event->source, $event->amount->negated()),
            default => null,
        };
    }

    private function move(string $allocation, FundingSourceRef $source, Money $amount): void
    {
        $minor = Values::minor($amount);

        BillingAllocation::query()->whereKey($allocation)->increment('allocated', $minor);

        BillingAllocationSource::query()->insertOrIgnore([
            'allocation_id' => $allocation,
            'source_key' => $source->key(),
            'currency' => $amount->getCurrency()->getCurrencyCode(),
            'allocated' => 0,
            'tenant_id' => $this->tenants->current()->toString(),
        ]);
        BillingAllocationSource::query()
            ->where('allocation_id', $allocation)
            ->where('source_key', $source->key())
            ->increment('allocated', $minor);
    }
}
