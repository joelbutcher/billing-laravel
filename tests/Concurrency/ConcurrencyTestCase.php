<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Concurrency;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Laravel\Testing\RacesProcesses;
use JoelButcher\Billing\Laravel\Tests\TestCase;

/**
 * Races real operating-system processes against a shared PostgreSQL database.
 *
 * The racing processes need to see each other's committed rows, so these tests run outside the
 * per-test transaction the rest of the suite uses, and empty every billing table afterwards.
 */
abstract class ConcurrencyTestCase extends TestCase
{
    use RacesProcesses;

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            self::markTestSkipped('SQLite serialises writers, so it cannot show this race.');
        }
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            /** @var list<object{tablename: string}> $tables */
            $tables = DB::select("select tablename from pg_tables where schemaname = current_schema() and tablename like 'billing\\_%'");

            foreach ($tables as $table) {
                DB::table($table->tablename)->truncate();
            }
        }

        parent::tearDown();
    }
}
