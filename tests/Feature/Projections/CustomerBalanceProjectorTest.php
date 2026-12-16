<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceRepository;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Laravel\Projections\Models\BillingCustomerBalance;

final class CustomerBalanceProjectorTest extends ProjectionTestCase
{
    public function test_the_available_balance_follows_credits_debits_and_applications(): void
    {
        $id = CustomerBalanceId::fromString('balance-cus-1');
        $order = OrderId::fromString('ord-1');

        $this->recording(function () use ($id, $order): void {
            $balance = CustomerBalance::open($id);
            $balance->credit(Money::of('80.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill));
            $balance->credit(Money::of('5.00', 'EUR'), CreditOrigin::of(CreditSource::Goodwill));
            $balance->debit(Money::of('10.00', 'GBP'));
            $balance->applyToOrder($order, Money::of('30.00', 'GBP'));
            $balance->reverseApplication($order, Money::of('5.00', 'GBP'));
            $this->resolve(CustomerBalanceRepository::class)->persist($balance);
        });
        $this->project($id);

        $gbp = BillingCustomerBalance::query()->where('balance_id', 'balance-cus-1')->where('currency', 'GBP')->sole();
        self::assertSame('cus-1', $gbp->customer_id);
        self::assertSame(4_500, $gbp->available);
        self::assertTrue($gbp->availableMoney()->isEqualTo(Money::of('45.00', 'GBP')));

        self::assertSame(500, BillingCustomerBalance::query()->where('balance_id', 'balance-cus-1')->where('currency', 'EUR')->value('available'));
    }
}
