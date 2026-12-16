<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Projections\Models\BillingRefund;
use JoelButcher\Billing\Laravel\Tests\Feature\Delivery\MultiTenant;

/**
 * Two tenants may reuse a payment id, so what has been refunded is only ever summed within the
 * tenant asked about, whichever tenant is current.
 */
final class MultiTenantRefundsTest extends ProjectionTestCase
{
    use MultiTenant;
    use RecordsRefunds;

    public function test_refunded_so_far_counts_only_the_named_tenant_s_refunds(): void
    {
        $this->refundAs('tenant-a', '30.00');
        $this->refundAs('tenant-b', '70.00');

        $sum = $this->resolve(TenantContext::class)->within(
            TenantId::fromString('tenant-b'),
            static fn (): Money => BillingRefund::refundedSoFar(TenantId::fromString('tenant-a'), PaymentId::fromString('pay-1')),
        );

        self::assertTrue(Money::of('30.00', 'GBP')->isEqualTo($sum), "Expected GBP 30.00, got {$sum}.");
        self::assertTrue(Money::of('70.00', 'GBP')->isEqualTo(BillingRefund::refundedSoFar(TenantId::fromString('tenant-b'), PaymentId::fromString('pay-1'))));
    }

    private function refundAs(string $tenant, string $amount): void
    {
        $this->resolve(TenantContext::class)->within(TenantId::fromString($tenant), function () use ($amount): void {
            $payment = $this->capturedPayment('pay-1');
            $refund = RefundId::fromString('refund-1');
            $this->request($refund, $payment, $amount);
            $this->project($payment, $refund);
        });
    }
}
