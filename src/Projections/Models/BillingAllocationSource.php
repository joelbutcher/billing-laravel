<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

/**
 * What one funding source has allocated to one allocation, net of reversals. `source_key` is a
 * FundingSourceRef key, such as `captured_payment:pay-123`.
 *
 * @property-read int $id
 * @property-read string $allocation_id
 * @property-read string $source_key
 * @property-read non-empty-string $currency
 * @property-read int $allocated minor units
 * @property-read string $tenant_id
 */
final class BillingAllocationSource extends BillingReadModel
{
    protected $table = 'billing_allocation_sources';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['allocated' => 'integer'];
    }
}
