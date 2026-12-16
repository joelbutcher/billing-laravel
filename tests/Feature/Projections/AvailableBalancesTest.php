<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceRepository;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Laravel\Projections\AvailableBalances;
use Psl\Vec;

final class AvailableBalancesTest extends ProjectionTestCase
{
    public function test_a_customer_with_no_credit_gets_an_explicit_zero(): void
    {
        $first = $this->placeOrder('ord-1', customerId: 'cus-1');
        $second = $this->placeOrder('ord-2', customerId: 'cus-2');
        $this->project($first, $second);

        $balances = $this->resolve(AvailableBalances::class)->availableFor($second, $first);

        self::assertSame(['ord-2', 'ord-1'], Vec\map($balances, static fn (AvailableBalance $b): string => $b->order->value));
        self::assertSame(['balance-cus-2', 'balance-cus-1'], Vec\map($balances, static fn (AvailableBalance $b): string => $b->balance->value));

        foreach ($balances as $balance) {
            self::assertTrue($balance->available->isZero());
            self::assertSame('GBP', $balance->available->getCurrency()->getCurrencyCode());
        }
    }

    public function test_a_customer_s_credit_is_what_is_left_after_applications(): void
    {
        $order = $this->placeOrder('ord-1', customerId: 'cus-1');
        $balanceId = CustomerBalanceId::fromString('balance-cus-1');

        $this->recording(function () use ($balanceId, $order): void {
            $balance = CustomerBalance::open($balanceId);
            $balance->credit(Money::of('50.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill));
            $balance->applyToOrder($order, Money::of('20.00', 'GBP'));
            $this->resolve(CustomerBalanceRepository::class)->persist($balance);
        });
        $this->project($order, $balanceId);

        $balances = $this->resolve(AvailableBalances::class)->availableFor($order);

        self::assertCount(1, $balances);
        self::assertSame('balance-cus-1', $balances[0]->balance->value);
        self::assertTrue($balances[0]->available->isEqualTo(Money::of('30.00', 'GBP')));
    }
}
