<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Concurrency;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Process\ConcurrentProcessModification;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Laravel\Process\DatabaseProcessStateStore;
use JoelButcher\Billing\Laravel\Process\SagaFactory;
use JoelButcher\Billing\Laravel\Tests\Feature\Process\ProcessFixtures;

final class ProcessStateStoreRaceTest extends ConcurrencyTestCase
{
    use ProcessFixtures;

    public function test_one_of_eight_processes_creating_a_saga_wins(): void
    {
        $key = self::settlementKey();

        $results = $this->race(8, function () use ($key): string {
            $process = self::placedSettlement($this->resolve(SagaFactory::class), $key);

            return $this->resolve(DatabaseProcessStateStore::class)
                ->save($key, $process, ProcessStateStore::NEW_PROCESS, $process->reaction())
                ->match(
                    err: static fn (ConcurrentProcessModification $clash): string => 'lost at '.$clash->expectedVersion,
                    ok: static fn (): string => 'won',
                );
        });

        self::assertCount(8, $results);
        self::assertSame(1, count(array_filter($results, static fn (mixed $r): bool => $r === 'won')));
        self::assertSame(7, count(array_filter($results, static fn (mixed $r): bool => $r === 'lost at 0')));
        self::assertSame(1, DB::table('billing_processes')->count());
        self::assertSame(2, DB::table('billing_process_effects')->count());
    }
}
