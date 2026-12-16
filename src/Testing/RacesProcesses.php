<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Testing;

use Closure;
use Illuminate\Database\DatabaseManager;
use JoelButcher\Billing\Laravel\Exceptions\CannotRaceProcesses;
use Throwable;

/**
 * Runs the same work in several operating-system processes at once, to prove a database guarantee
 * holds under real concurrency rather than one connection taking turns.
 *
 * Each process forks from the test, reconnects to the database on its own session, waits for a shared start
 * time and runs the work. What the work returns comes back to the test in process order.
 *
 * The racing processes see only committed rows, so a test that races must not run inside the
 * per-test transaction of RefreshDatabase. Race against a server database: SQLite serialises
 * writers, so it cannot show a race.
 */
trait RacesProcesses
{
    /**
     * @param  positive-int  $processes
     * @param  Closure(): mixed  $work  its return value must be serializable
     * @return list<mixed>
     *
     * @throws CannotRaceProcesses when pcntl is missing, a fork fails or a racing process throws
     */
    protected function race(int $processes, Closure $work): array
    {
        if (! function_exists('pcntl_fork')) {
            throw CannotRaceProcesses::withoutPcntl();
        }

        $manager = app(DatabaseManager::class);

        // A child must not inherit an open connection: closing it there would end the parent's session.
        foreach (array_keys($manager->getConnections()) as $name) {
            $manager->disconnect($name);
        }

        $startAt = microtime(true) + 0.25 + ($processes * 0.05);
        $children = [];

        for ($index = 0; $index < $processes; $index++) {
            $file = tempnam(sys_get_temp_dir(), 'billing-race-');

            if ($file === false) {
                throw CannotRaceProcesses::withoutTemporaryFile();
            }

            $pid = pcntl_fork();

            if ($pid === -1) {
                throw CannotRaceProcesses::forkFailed();
            }

            if ($pid === 0) {
                self::runRacingProcess($manager, $startAt, $work, $file);
            }

            $children[] = ['pid' => $pid, 'file' => $file];
        }

        $results = [];

        foreach ($children as $index => $child) {
            pcntl_waitpid($child['pid'], $status);

            $outcome = @unserialize((string) file_get_contents($child['file']));
            @unlink($child['file']);

            if (! is_array($outcome) || ! array_key_exists('value', $outcome)) {
                throw CannotRaceProcesses::processFailed(
                    $index,
                    is_array($outcome) && is_string($outcome['error'] ?? null) ? $outcome['error'] : 'it returned nothing',
                );
            }

            $results[] = $outcome['value'];
        }

        return $results;
    }

    /**
     * @param  Closure(): mixed  $work
     */
    private static function runRacingProcess(DatabaseManager $manager, float $startAt, Closure $work, string $file): never
    {
        try {
            // Reconnecting refreshes the PDO on the connection objects the container already
            // handed out, so every service in this process talks over its own session.
            foreach (array_keys($manager->getConnections()) as $name) {
                $manager->reconnect($name);
            }

            if (microtime(true) < $startAt) {
                time_sleep_until($startAt);
            }

            $outcome = ['value' => $work()];
        } catch (Throwable $exception) {
            $outcome = ['error' => $exception::class.': '.$exception->getMessage()];
        }

        file_put_contents($file, serialize($outcome));

        // Leave without running the parent's shutdown handlers or destructors.
        posix_kill(posix_getpid(), SIGKILL);

        exit(1);
    }
}
