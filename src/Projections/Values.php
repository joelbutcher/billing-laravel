<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Core\Shared\Instants;

/**
 * Converts between the core's value types and the columns the read models store them in.
 *
 * Money is stored as an integer in the currency's minor units next to its currency code, so sums
 * and comparisons in SQL are exact. Instants are stored as UTC timestamps to the microsecond.
 */
final class Values
{
    public static function minor(Money $money): int
    {
        return $money->getMinorAmount()->toInt();
    }

    /**
     * @param  non-empty-string  $currency
     */
    public static function money(int $minor, string $currency): Money
    {
        return Money::ofMinor($minor, $currency);
    }

    public static function timestamp(Instant $instant): string
    {
        return Instants::toNative($instant)->format('Y-m-d H:i:s.u');
    }
}
