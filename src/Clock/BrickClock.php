<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Clock;

use Brick\DateTime\Clock;
use Brick\DateTime\Clock\SystemClock;
use DateTimeImmutable;
use JoelButcher\Billing\Core\Shared\Instants;
use Psr\Clock\ClockInterface;

/**
 * A PSR-20 clock that reads a brick/date-time clock, for an application that keeps its time in
 * brick rather than Carbon. Select it with `billing.clock.driver` set to `brick`.
 *
 * It returns the brick clock's time in UTC, truncated to the microsecond. Laravel's time-travel
 * helpers do not move it: to control time in a test, bind a BrickClock wrapping a FixedClock, or
 * keep the `carbon` driver.
 */
final readonly class BrickClock implements ClockInterface
{
    public function __construct(private Clock $clock = new SystemClock) {}

    public function now(): DateTimeImmutable
    {
        return Instants::toNative($this->clock->getTime());
    }
}
