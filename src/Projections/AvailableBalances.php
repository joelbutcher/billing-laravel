<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Laravel\Projections\Models\BillingCustomerBalance;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Projections\Models\BillingShortfallSettlingBalance;
use Psl\Vec;

/**
 * Answers how much stored credit each order's customer can draw on, from the order and customer
 * balance read models.
 *
 * Each customer's credit lives on the balance stream `balance-{customerId}`, in the order's
 * currency. A customer with no credit gets an explicit zero on that stream, because an unanswered
 * question would make the settlement saga keep asking instead of moving on. The saga only draws a
 * positive balance, so a stream that was never opened is never addressed. An order not yet
 * projected is left out. Each answer also says whether the balance settles shortfalls, which decides
 * whether the saga has it claim what it cannot cover now.
 */
final readonly class AvailableBalances
{
    /**
     * @return list<AvailableBalance> one per known order, in the order asked
     */
    public function availableFor(OrderId ...$orders): array
    {
        $rows = BillingOrder::query()
            ->whereIn('order_id', Vec\map($orders, static fn (OrderId $order): string => $order->value))
            ->get()
            ->keyBy('order_id')
            ->all();

        return Vec\filter_nulls(Vec\map($orders, static function (OrderId $order) use ($rows): ?AvailableBalance {
            $row = $rows[$order->value] ?? null;

            if (! $row instanceof BillingOrder) {
                return null;
            }

            $balanceId = self::balanceOf($row->customer_id);
            $available = BillingCustomerBalance::query()
                ->where('balance_id', $balanceId)
                ->where('currency', $row->currency)
                ->first();

            return new AvailableBalance(
                $order,
                CustomerBalanceId::fromString($balanceId),
                Values::money(max(0, $available->available ?? 0), $row->currency),
                BillingShortfallSettlingBalance::query()->where('balance_id', $balanceId)->exists(),
            );
        }));
    }

    /**
     * The balance stream a customer's credit lives on.
     */
    public static function balanceOf(string $customerId): string
    {
        return 'balance-'.$customerId;
    }
}
