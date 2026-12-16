<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Concurrency;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Laravel\Ports\DatabaseDeadlineScheduler;

final class DeadlineClaimRaceTest extends ConcurrencyTestCase
{
    public function test_a_due_deadline_is_claimed_once(): void
    {
        $scheduler = $this->resolve(DatabaseDeadlineScheduler::class);
        $deadline = DeadlineId::fromString('deadline-raced');
        $at = Instant::of(1_800_000_000);
        $process = new ProcessStateKey(OrderSettlementProcess::type(), TenantId::fromString('tenant-1'), CorrelationId::fromString('corr-1'), 'ord-1');

        $scheduler->forProcess($process, static fn () => $scheduler->schedule($deadline, $at, new DeadlineFired($deadline, $at)));

        $results = $this->race(8, fn (): int => count($this->resolve(DatabaseDeadlineScheduler::class)->claimDue($at->plusSeconds(60), 10)));

        self::assertCount(8, $results);
        self::assertSame(1, array_sum(array_map(static fn (mixed $claimed): int => is_int($claimed) ? $claimed : 0, $results)));
    }
}
