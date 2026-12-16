<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Concurrency;

use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;

final class IdempotencyGuardRaceTest extends ConcurrencyTestCase
{
    public function test_one_of_eight_racing_processes_wins_a_claim(): void
    {
        $results = $this->race(8, fn (): bool => $this->resolve(IdempotencyGuard::class)->claim(
            IdempotencyKey::fromString('acme:evt_raced'),
        ));

        self::assertCount(8, $results);
        self::assertSame(1, count(array_filter($results, static fn (mixed $won): bool => $won === true)));
        self::assertSame(7, count(array_filter($results, static fn (mixed $won): bool => $won === false)));
    }
}
