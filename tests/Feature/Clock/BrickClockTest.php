<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Clock;

use Brick\DateTime\Clock\FixedClock;
use Brick\DateTime\Instant;
use JoelButcher\Billing\Laravel\Clock\BrickClock;
use PHPUnit\Framework\TestCase;

final class BrickClockTest extends TestCase
{
    public function test_it_reports_the_wrapped_brick_clock_s_time(): void
    {
        $now = new BrickClock(new FixedClock(Instant::of(1_000, 123_456_000)))->now();

        self::assertSame('1000.123456', $now->format('U.u'));
        self::assertSame('+00:00', $now->format('P'));
    }

    public function test_it_reads_the_system_time_by_default(): void
    {
        $before = time();
        $now = new BrickClock()->now()->getTimestamp();

        self::assertGreaterThanOrEqual($before, $now);
        self::assertLessThanOrEqual(time(), $now);
    }
}
