<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Clock;

use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Clock\CarbonClock;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class CarbonClockTest extends TestCase
{
    public function test_it_follows_laravel_time_travel(): void
    {
        $clock = new CarbonClock;

        $this->travelTo('2026-01-01 00:00:00');
        self::assertSame(1_767_225_600, Instants::now($clock)->getEpochSecond());

        $this->travel(8)->days();
        self::assertSame(1_767_225_600 + 8 * 86_400, Instants::now($clock)->getEpochSecond());
    }

    public function test_it_keeps_microseconds(): void
    {
        $this->travelTo('2026-01-01 00:00:00.250001');

        self::assertSame(250_001_000, Instants::now(new CarbonClock)->getNano());
    }

    public function test_it_reads_in_utc_whatever_the_application_timezone(): void
    {
        date_default_timezone_set('Europe/London');

        try {
            $this->travelTo('2026-07-01 12:00:00 UTC');
            $now = new CarbonClock()->now();
        } finally {
            date_default_timezone_set('UTC');
        }

        self::assertSame('+00:00', $now->format('P'));
        self::assertSame('2026-07-01 12:00:00', $now->format('Y-m-d H:i:s'));
    }
}
