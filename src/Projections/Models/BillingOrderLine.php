<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

/**
 * One line on an order. `tax_code` lists the line's tax codes, comma-separated, or is null for an
 * untaxed line; `tax_amount` is all of the line's tax, `net` the line less its tax and `gross` its
 * total.
 *
 * @property-read int $id
 * @property-read string $order_id
 * @property-read string $line_id
 * @property-read string $description
 * @property-read int $quantity
 * @property-read non-empty-string $currency
 * @property-read int $unit_price minor units
 * @property-read string|null $tax_code
 * @property-read int $tax_amount minor units
 * @property-read int $net minor units
 * @property-read int $gross minor units
 * @property-read non-empty-string|null $credits_order_id the order a credit line gives back part of
 * @property-read non-empty-string|null $credits_line_id the line of that order it credits
 * @property-read string $tenant_id
 */
final class BillingOrderLine extends BillingReadModel
{
    protected $table = 'billing_order_lines';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'tax_amount' => 'integer',
            'net' => 'integer',
            'gross' => 'integer',
        ];
    }
}
