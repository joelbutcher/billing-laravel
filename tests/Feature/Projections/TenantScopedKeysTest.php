<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceRepository;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Projections\AvailableBalances;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocation;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocationSource;
use JoelButcher\Billing\Laravel\Projections\Models\BillingCustomerBalance;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrderLine;
use JoelButcher\Billing\Laravel\Projections\Models\BillingPayment;
use JoelButcher\Billing\Laravel\Tests\Feature\Delivery\MultiTenant;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;

/**
 * Two tenants that reuse the same order, customer, balance and payment ids each get their own rows
 * in every read model.
 */
final class TenantScopedKeysTest extends ProjectionTestCase
{
    use MultiTenant;

    public function test_the_same_ids_in_two_tenants_project_into_separate_rows(): void
    {
        $this->as('tenant-a', fn () => $this->recordEverything('100.00', '30.00'));
        $this->as('tenant-b', fn () => $this->recordEverything('250.00', '70.00'));

        $this->as('tenant-a', fn () => $this->assertTenantSees(10_000, 3_000));
        $this->as('tenant-b', fn () => $this->assertTenantSees(25_000, 7_000));

        foreach ([BillingOrder::class, BillingOrderLine::class, BillingAllocation::class, BillingAllocationSource::class, BillingCustomerBalance::class, BillingPayment::class] as $model) {
            self::assertSame(2, $model::query()->withoutGlobalScope('billing-tenant')->count(), $model);
        }
    }

    public function test_the_available_balance_is_each_tenant_s_own(): void
    {
        $this->as('tenant-a', fn () => $this->recordEverything('100.00', '30.00'));
        $this->as('tenant-b', fn () => $this->recordEverything('250.00', '70.00'));

        $available = fn (): string => (string) $this->resolve(AvailableBalances::class)->availableFor(OrderId::fromString('ord-1'))[0]->available->getAmount();

        self::assertSame('30.00', $this->as('tenant-a', $available));
        self::assertSame('70.00', $this->as('tenant-b', $available));
    }

    private function recordEverything(string $amount, string $credit): void
    {
        $order = $this->placeOrder('ord-1', 'cus-1', $amount);
        $allocation = $this->allocate($order, $amount, $amount);

        $balance = CustomerBalanceId::fromString(AvailableBalances::balanceOf('cus-1'));
        $payment = PaymentId::fromString('pay-1');

        $this->recording(function () use ($balance, $credit, $payment, $amount, $order): void {
            $stream = CustomerBalance::open($balance);
            $stream->credit(Money::of($credit, 'GBP'), CreditOrigin::of(CreditSource::Goodwill));
            $this->resolve(CustomerBalanceRepository::class)->persist($stream);

            $this->resolve(PaymentRepository::class)->persist(Payment::initiate(new InitiatePayment(
                $payment,
                MethodFamily::Instant,
                Money::of($amount, 'GBP'),
                Provider::fromString('acme'),
                new Some($order),
                new None,
            )));
        });

        $this->project($order, $allocation, $balance, $payment);
    }

    private function assertTenantSees(int $amount, int $credit): void
    {
        self::assertSame($amount, BillingOrder::query()->findOrFail('ord-1')->amount_due);
        self::assertSame($amount, BillingOrderLine::query()->where('order_id', 'ord-1')->sole()->gross);
        self::assertSame($amount, BillingAllocation::query()->findOrFail('alloc-ord-1')->allocated);
        self::assertSame($amount, BillingAllocationSource::query()->where('allocation_id', 'alloc-ord-1')->sole()->allocated);
        self::assertSame($credit, BillingCustomerBalance::query()->where('balance_id', 'balance-cus-1')->sole()->available);
        self::assertSame($amount, BillingPayment::query()->findOrFail('pay-1')->amount);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function as(string $tenant, callable $work): mixed
    {
        return $this->resolve(TenantContext::class)->within(TenantId::fromString($tenant), $work(...));
    }
}
