<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EventSourcing;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\PaginationCursor;
use Generator;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Env;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Laravel\BillingServiceProvider;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Testing\Contract\AgencyPlacementStoreTestCase;
use Orchestra\Testbench\Foundation\Application as Testbench;

/**
 * Runs the core's own contract for a placement store against the adapter's message repository, on the database
 * the rest of the suite runs on.
 */
final class AgencyPlacementStoreTest extends AgencyPlacementStoreTestCase
{
    private ?Application $app = null;

    protected function tearDown(): void
    {
        $this->app?->make(ConnectionInterface::class)->rollBack();
        $this->app?->flush();
        HandleExceptions::flushState($this);
        Artisan::forgetBootstrappers();

        parent::tearDown();
    }

    protected function messageRepository(): MessageRepository
    {
        $this->app = Testbench::create();
        $connection = Env::get('DB_CONNECTION', 'sqlite');
        $this->app->make(Repository::class)->set('database.default', is_string($connection) ? $connection : 'sqlite');
        $this->app->register(BillingServiceProvider::class);
        $this->app->make(Kernel::class)->call('migrate');
        $this->app->make(ConnectionInterface::class)->beginTransaction();

        return new readonly class($this->app) implements MessageRepository
        {
            public function __construct(private Application $app) {}

            /**
             * The contract stamps EventSauce's own headers only, so the adapter's are added here.
             */
            public function persist(Message ...$messages): void
            {
                $this->app->make(CorrelationContext::class)->within(CorrelationId::fromString('corr-1'), function () use ($messages): void {
                    $decorator = $this->app->make(MessageDecorator::class);
                    $this->app->make(MessageRepository::class)->persist(...array_map($decorator->decorate(...), $messages));
                });
            }

            public function retrieveAll(AggregateRootId $id): Generator
            {
                return $this->app->make(MessageRepository::class)->retrieveAll($id);
            }

            public function retrieveAllAfterVersion(AggregateRootId $id, int $aggregateRootVersion): Generator
            {
                return $this->app->make(MessageRepository::class)->retrieveAllAfterVersion($id, $aggregateRootVersion);
            }

            public function paginate(PaginationCursor $cursor): Generator
            {
                return $this->app->make(MessageRepository::class)->paginate($cursor);
            }
        };
    }
}
