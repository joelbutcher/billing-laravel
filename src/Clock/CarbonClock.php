<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Clock;

use DateTimeImmutable;
use Illuminate\Support\Facades\Date;
use Psr\Clock\ClockInterface;

/**
 * The default clock: it reads the time through Laravel's Date facade, in UTC.
 *
 * `Carbon::setTestNow()`, `travelTo()` and `travel()` all set the time the facade reads, so a test
 * that travels in time moves every command's timestamp, every message's time of recording and
 * every deadline check together.
 */
final readonly class CarbonClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return Date::now()->toImmutable()->setTimezone('UTC')->toDateTimeImmutable();
    }
}
