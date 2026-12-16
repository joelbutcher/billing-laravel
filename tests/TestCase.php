<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;
use JoelButcher\Billing\Laravel\BillingServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Boots a Laravel application with the adapter registered and its migrations run.
 *
 * The database comes from the environment: `DB_CONNECTION` picks the connection (SQLite in memory
 * by default), and the usual `DB_*` variables point it at a real server, so the same suite proves
 * the adapter against SQLite and PostgreSQL.
 */
abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    /**
     * @return list<class-string<ServiceProvider>>
     */
    protected function getPackageProviders($app): array
    {
        return [BillingServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $connection = Env::get('DB_CONNECTION', 'sqlite');

        $app['config']->set('database.default', is_string($connection) ? $connection : 'sqlite');
    }

    protected function application(): Application
    {
        return $this->app ?? self::fail('The test application has not been booted.');
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $abstract
     * @return T
     */
    protected function resolve(string $abstract): object
    {
        $instance = $this->application()->make($abstract);

        return $instance instanceof $abstract ? $instance : self::fail("{$abstract} did not resolve to an instance of itself.");
    }
}
