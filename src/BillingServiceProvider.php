<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\MessageConsumer;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDecoratorChain;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use EventSauce\EventSourcing\SynchronousMessageDispatcher;
use EventSauce\MessageOutbox\OutboxRepository;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use JoelButcher\Billing\Contracts\Allocation\AllocationRepository;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceRepository;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceRepository;
use JoelButcher\Billing\Contracts\Financing\LenderStatementRepository;
use JoelButcher\Billing\Contracts\Ledger\AgencyChart;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementRepository;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasisRouting;
use JoelButcher\Billing\Contracts\Ledger\LedgerRepository;
use JoelButcher\Billing\Contracts\Ledger\PlacementPolicy;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsRepository;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
use JoelButcher\Billing\Contracts\Ports\DeadlineScheduler;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayRegistry;
use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Ports\OrderCorrelations;
use JoelButcher\Billing\Contracts\Process\ObligationTargetResolver;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Contracts\Refunds\RefundRepository;
use JoelButcher\Billing\Contracts\Settlement\SettlementRepository;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPlacementPolicy;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceEndingReturned;
use JoelButcher\Billing\Core\Process\Notification\LenderAdvanceReturned;
use JoelButcher\Billing\Core\Process\Notification\PaymentChargedBack;
use JoelButcher\Billing\Core\Process\Notification\RefundReversalSettled;
use JoelButcher\Billing\Core\Process\Notification\RefundSettled;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use JoelButcher\Billing\Infra\Shared\CausationContext;
use JoelButcher\Billing\Infra\Shared\CausationMessageDecorator;
use JoelButcher\Billing\Infra\Shared\EventIdMessageDecorator;
use JoelButcher\Billing\Infra\Shared\ShortfallCorrelationMessageDecorator;
use JoelButcher\Billing\Laravel\Clock\BrickClock;
use JoelButcher\Billing\Laravel\Clock\CarbonClock;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Commands\CommandHandler;
use JoelButcher\Billing\Laravel\Commands\Handlers\AllocationHandler;
use JoelButcher\Billing\Laravel\Commands\Handlers\CustomerBalanceHandler;
use JoelButcher\Billing\Laravel\Commands\Handlers\LenderAdvanceHandler;
use JoelButcher\Billing\Laravel\Commands\Handlers\LenderStatementHandler;
use JoelButcher\Billing\Laravel\Commands\Handlers\OrderingHandler;
use JoelButcher\Billing\Laravel\Commands\Handlers\PaymentsHandler;
use JoelButcher\Billing\Laravel\Commands\Handlers\RefundsHandler;
use JoelButcher\Billing\Laravel\Commands\Handlers\SettlementHandler;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\SingleTenantResolver;
use JoelButcher\Billing\Laravel\Context\TenancyMode;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Context\TenantResolver;
use JoelButcher\Billing\Laravel\Delivery\BillingMessageConsumer;
use JoelButcher\Billing\Laravel\Delivery\Console\DiscardCommand;
use JoelButcher\Billing\Laravel\Delivery\Console\FireDeadlinesCommand;
use JoelButcher\Billing\Laravel\Delivery\Console\ParkedCommand;
use JoelButcher\Billing\Laravel\Delivery\Console\RelayCommand;
use JoelButcher\Billing\Laravel\Delivery\Console\RetryCommand;
use JoelButcher\Billing\Laravel\Delivery\Console\StatusCommand;
use JoelButcher\Billing\Laravel\Delivery\FailurePolicy;
use JoelButcher\Billing\Laravel\Delivery\ParkedWork;
use JoelButcher\Billing\Laravel\Delivery\Relay;
use JoelButcher\Billing\Laravel\EventSourcing\ContextualTenantDecorator;
use JoelButcher\Billing\Laravel\EventSourcing\CorrelationDecorator;
use JoelButcher\Billing\Laravel\EventSourcing\MessageStoreFactory;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStoreAgencyPlacementRepository;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStoreAllocationRepository;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStoreCustomerBalanceRepository;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStoreLedgerRepository;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStoreLenderAdvanceRepository;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStoreLenderStatementRepository;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStoreOrderRepository;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStorePaymentRepository;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStorePrincipalTermsRepository;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStoreRefundRepository;
use JoelButcher\Billing\Laravel\EventSourcing\Repositories\EventStoreSettlementRepository;
use JoelButcher\Billing\Laravel\EventSourcing\StreamOrderCorrelations;
use JoelButcher\Billing\Laravel\EventSourcing\TenantStampedOutboxRepository;
use JoelButcher\Billing\Laravel\Exceptions\AgencyResolverNotBound;
use JoelButcher\Billing\Laravel\Exceptions\HoldingBasisNotBound;
use JoelButcher\Billing\Laravel\Exceptions\InvalidClockDriver;
use JoelButcher\Billing\Laravel\Exceptions\InvalidLedgerChart;
use JoelButcher\Billing\Laravel\Exceptions\InvalidWindow;
use JoelButcher\Billing\Laravel\Exceptions\TenantResolverNotBound;
use JoelButcher\Billing\Laravel\Exceptions\UnsignedWebhooksInProduction;
use JoelButcher\Billing\Laravel\Gateways\Checkout\RefundPayment;
use JoelButcher\Billing\Laravel\Gateways\ConfiguredGatewayRegistry;
use JoelButcher\Billing\Laravel\Gateways\StreamWorkflows;
use JoelButcher\Billing\Laravel\Gateways\WebhookIngestor;
use JoelButcher\Billing\Laravel\Ports\DatabaseDeadlineScheduler;
use JoelButcher\Billing\Laravel\Ports\DatabaseIdempotencyGuard;
use JoelButcher\Billing\Laravel\Ports\UlidIdGenerator;
use JoelButcher\Billing\Laravel\Process\DatabaseProcessStateStore;
use JoelButcher\Billing\Laravel\Process\EffectApplier;
use JoelButcher\Billing\Laravel\Process\EffectCodec;
use JoelButcher\Billing\Laravel\Process\EffectOutbox;
use JoelButcher\Billing\Laravel\Process\FactResolver;
use JoelButcher\Billing\Laravel\Process\ProcessRunner;
use JoelButcher\Billing\Laravel\Process\SagaFactory;
use JoelButcher\Billing\Laravel\Process\State\StateMappers;
use JoelButcher\Billing\Laravel\Projections\AvailableBalances;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\ObligationTargets;
use JoelButcher\Billing\Laravel\Projections\ProjectionRunner;
use JoelButcher\Billing\Laravel\Projections\Projector;
use JoelButcher\Billing\Laravel\Projections\Projectors\AllocationProjector;
use JoelButcher\Billing\Laravel\Projections\Projectors\CustomerBalanceProjector;
use JoelButcher\Billing\Laravel\Projections\Projectors\LedgerProjector;
use JoelButcher\Billing\Laravel\Projections\Projectors\LenderAdvanceProjector;
use JoelButcher\Billing\Laravel\Projections\Projectors\OrderProjector;
use JoelButcher\Billing\Laravel\Projections\Projectors\PaymentProjector;
use JoelButcher\Billing\Laravel\Projections\Projectors\RefundProjector;
use JoelButcher\Billing\Laravel\Reactors\CreditTopUps;
use JoelButcher\Billing\Laravel\Reactors\DrivePaidState;
use JoelButcher\Billing\Laravel\Reactors\DriveRefundedState;
use JoelButcher\Billing\Laravel\Reactors\OpenAllocations;
use JoelButcher\Billing\Laravel\Reactors\PlacementPosting\AgencyComponentsResolver;
use JoelButcher\Billing\Laravel\Reactors\PlacementPosting\AgencyPlacementPosting;
use JoelButcher\Billing\Laravel\Reactors\PlacementPosting\PlacementPosting;
use JoelButcher\Billing\Laravel\Reactors\PlacementPosting\PolicyPlacementPosting;
use JoelButcher\Billing\Laravel\Reactors\PostToLedger;
use JoelButcher\Billing\Laravel\Reactors\Reactor;
use JoelButcher\Billing\Laravel\Reactors\ReactorRunner;
use LogicException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Wires the billing core's ports into a Laravel application.
 *
 * The provider is auto-discovered. Publish its config with
 * `php artisan vendor:publish --tag=billing-config` to change the defaults; its migrations
 * run with the application's own.
 *
 * In single-tenant mode nothing else is needed. In multi-tenant mode, bind a TenantResolver in your
 * own provider's register() method; booting without one fails with TenantResolverNotBound.
 */
final class BillingServiceProvider extends ServiceProvider
{
    /** Tag a Projector with this to have the ProjectionRunner feed it every message it reads. */
    public const string PROJECTORS_TAG = 'billing.projectors';

    /** Tag a CommandHandler with this to route the commands it handles through the CommandBus. */
    public const string COMMAND_HANDLERS_TAG = 'billing.command-handlers';

    /**
     * Tag a Reactor, or any EventSauce MessageConsumer, with this to have the relay hand it every
     * message, after the projections and before the sagas. A Reactor is run through a
     * ReactorRunner, which claims each message for it; a plain MessageConsumer must tolerate
     * redelivery itself.
     */
    public const string REACTORS_TAG = 'billing.reactors';

    public function register(): void
    {
        $this->mergeConfigFrom(self::path('config/billing.php'), 'billing');

        $this->app->singleton(ClockInterface::class, static fn (Application $app): ClockInterface => self::clock($app));
        $this->app->singleton(IdGenerator::class, UlidIdGenerator::class);

        $this->app->singleton(
            TenantContext::class,
            static fn (Application $app): TenantContext => new TenantContext(self::tenancyMode($app)),
        );
        $this->app->singleton(CorrelationContext::class);

        if (self::tenancyMode($this->app) === TenancyMode::Single) {
            $this->app->singleton(TenantResolver::class, SingleTenantResolver::class);
        }

        $this->app->singleton(IdempotencyGuard::class, DatabaseIdempotencyGuard::class);
        $this->app->when(DatabaseIdempotencyGuard::class)
            ->needs(ConnectionInterface::class)
            ->give(static fn (Application $app): ConnectionInterface => self::connection($app));

        $this->registerEventStore();
        $this->registerProjections();
        $this->registerCommandBus();

        // The mappers that store each shipped saga's state as JSON and rebuild it.
        $this->app->singleton(StateMappers::class, static fn (): StateMappers => StateMappers::shipped());

        $this->registerProcesses();
        $this->registerLedger();
        $this->registerReactors();
        $this->registerDelivery();
        $this->registerGateways();
    }

    public function boot(): void
    {
        if (self::tenancyMode($this->app) === TenancyMode::Multi && ! $this->app->bound(TenantResolver::class)) {
            throw TenantResolverNotBound::inMultiTenantMode();
        }

        $this->publishes(
            [self::path('config/billing.php') => $this->app->configPath('billing.php')],
            'billing-config',
        );

        $this->loadMigrationsFrom(self::path('database/migrations'));

        // A wrongly configured gateway fails the boot, not the first checkout, and so do unverified
        // webhooks in production.
        $gateways = $this->app->make(ConfiguredGatewayRegistry::class);
        $gateways->assertWellFormed();
        $unverified = $gateways->unverifiedProviders();

        if ($unverified !== [] && $this->app->environment('production')) {
            throw UnsignedWebhooksInProduction::for($unverified);
        }

        RateLimiter::for('billing-webhooks', static function (Request $request): Limit {
            $provider = $request->route('provider');

            return Limit::perMinute(600)->by('billing-webhooks:'.(is_string($provider) ? $provider : ''));
        });

        if (! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            $this->loadRoutesFrom(self::path('routes/webhooks.php'));
        }

        // Paid and refunded state follow the notifications the sagas raise once reversals land.
        $events = $this->app->make('events');
        $events->listen(PaymentChargedBack::class, [DrivePaidState::class, 'afterChargeback']);
        $events->listen(LenderAdvanceReturned::class, [DrivePaidState::class, 'afterAdvanceReturned']);
        $events->listen(RefundReversalSettled::class, [DrivePaidState::class, 'afterRefundReversed']);
        $events->listen(RefundSettled::class, [DriveRefundedState::class, 'handle']);
        $events->listen(LenderAdvanceReturned::class, [DriveRefundedState::class, 'afterAdvanceReturned']);
        $events->listen(LenderAdvanceEndingReturned::class, [DriveRefundedState::class, 'afterEarlyEnding']);

        if ($this->app->runningInConsole()) {
            $this->commands([
                RelayCommand::class,
                FireDeadlinesCommand::class,
                ParkedCommand::class,
                RetryCommand::class,
                DiscardCommand::class,
                StatusCommand::class,
            ]);
        }

        // The relay run is also the sweep that catches a RelayMessages job lost in a crash.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('billing:relay')->everyMinute()->withoutOverlapping();
            $schedule->command('billing:fire-deadlines')->everyMinute()->withoutOverlapping();
        });
    }

    /**
     * One inflector, serializer, decorator chain, message store and dispatcher, shared by every
     * repository, so every stored message carries the same frozen names and the same headers.
     */
    private function registerEventStore(): void
    {
        $this->app->singleton(ClassNameInflector::class, static fn (): ClassNameInflector => BillingClassNames::inflector());
        $this->app->singleton(
            MessageSerializer::class,
            static fn (Application $app): MessageSerializer => new ConstructingMessageSerializer($app->make(ClassNameInflector::class)),
        );

        // One instance: the decorator reads it, and the effect applier sets it around a caused command.
        $this->app->singleton(CausationContext::class);

        $this->app->singleton(OrderCorrelations::class, StreamOrderCorrelations::class);
        $this->app->singleton(MessageDecorator::class, static fn (Application $app): MessageDecorator => new MessageDecoratorChain(
            new DefaultHeadersDecorator(inflector: $app->make(ClassNameInflector::class), clock: $app->make(ClockInterface::class)),
            new EventIdMessageDecorator($app->make(IdGenerator::class)),
            $app->make(ContextualTenantDecorator::class),
            new CausationMessageDecorator($app->make(CausationContext::class)),
            $app->make(CorrelationDecorator::class),
            // Last: it replaces the correlation of a shortfall fact with its order's.
            new ShortfallCorrelationMessageDecorator($app->make(OrderCorrelations::class)),
        ));

        $this->app->singleton(MessageStoreFactory::class, static fn (Application $app): MessageStoreFactory => new MessageStoreFactory(
            self::connection($app),
            $app->make(MessageSerializer::class),
            $app->make(TenantContext::class),
        ));
        $this->app->singleton(OutboxRepository::class, static fn (Application $app): OutboxRepository => $app->make(MessageStoreFactory::class)->outbox());
        $this->app->singleton(MessageRepository::class, static fn (Application $app): MessageRepository => $app->make(MessageStoreFactory::class)->transactional(
            $app->make(OutboxRepository::class),
        ));

        // Nothing is dispatched synchronously: the relay delivers every message from the outbox.
        $this->app->singleton(MessageDispatcher::class, static fn (): MessageDispatcher => new SynchronousMessageDispatcher);

        $this->app->singleton(OrderRepository::class, EventStoreOrderRepository::class);
        $this->app->singleton(PaymentRepository::class, EventStorePaymentRepository::class);
        $this->app->singleton(RefundRepository::class, EventStoreRefundRepository::class);
        $this->app->singleton(AllocationRepository::class, EventStoreAllocationRepository::class);
        $this->app->singleton(CustomerBalanceRepository::class, EventStoreCustomerBalanceRepository::class);
        $this->app->singleton(LedgerRepository::class, EventStoreLedgerRepository::class);
        $this->app->singleton(AgencyPlacementRepository::class, EventStoreAgencyPlacementRepository::class);
        $this->app->singleton(PrincipalTermsRepository::class, EventStorePrincipalTermsRepository::class);
        $this->app->singleton(LenderAdvanceRepository::class, EventStoreLenderAdvanceRepository::class);
        $this->app->singleton(LenderStatementRepository::class, EventStoreLenderStatementRepository::class);
        $this->app->singleton(SettlementRepository::class, EventStoreSettlementRepository::class);
    }

    /**
     * The adapter's projectors, tagged `billing.projectors` beside any the application
     * tags, and the read-side answers the sagas resolve facts from.
     */
    private function registerProjections(): void
    {
        $this->app->singleton(GatewayReferences::class, static fn (Application $app): GatewayReferences => new GatewayReferences(
            self::connection($app),
            $app->make(TenantContext::class),
        ));

        $projectors = [
            OrderProjector::class,
            PaymentProjector::class,
            AllocationProjector::class,
            CustomerBalanceProjector::class,
            LedgerProjector::class,
            LenderAdvanceProjector::class,
            RefundProjector::class,
        ];

        foreach ($projectors as $projector) {
            $this->app->singleton($projector);
        }

        $this->app->tag($projectors, self::PROJECTORS_TAG);

        $this->app->singleton(ProjectionRunner::class, static function (Application $app): ProjectionRunner {
            $projectors = [];

            foreach ($app->tagged(self::PROJECTORS_TAG) as $projector) {
                if ($projector instanceof Projector) {
                    $projectors[] = $projector;
                }
            }

            return new ProjectionRunner(self::connection($app), $app->make(TenantContext::class), ...$projectors);
        });

        $this->app->singleton(ObligationTargetResolver::class, ObligationTargets::class);
        $this->app->singleton(AvailableBalances::class);
    }

    /**
     * One handler per aggregate, tagged `billing.command-handlers` beside any the application
     * tags. The bus is built afresh on each resolve, so it always dispatches its relay job through
     * the container's current bus dispatcher.
     */
    private function registerCommandBus(): void
    {
        $handlers = [
            OrderingHandler::class,
            PaymentsHandler::class,
            RefundsHandler::class,
            AllocationHandler::class,
            CustomerBalanceHandler::class,
            LenderAdvanceHandler::class,
            LenderStatementHandler::class,
            SettlementHandler::class,
        ];

        $this->app->tag($handlers, self::COMMAND_HANDLERS_TAG);

        $this->app->bind(CommandBus::class, static function (Application $app): CommandBus {
            $handlers = [];

            foreach ($app->tagged(self::COMMAND_HANDLERS_TAG) as $handler) {
                if ($handler instanceof CommandHandler) {
                    $handlers[] = $handler;
                }
            }

            $config = $app->make('config');
            $connection = $config->get('billing.queue.connection');
            $queue = $config->get('billing.queue.name');

            return new CommandBus(
                self::connection($app),
                $app->make(CausationContext::class),
                $app->make(Dispatcher::class),
                is_string($connection) ? $connection : null,
                is_string($queue) ? $queue : null,
                ...$handlers,
            );
        });
    }

    /**
     * The saga factory, built with the windows in `billing.windows`, the process store and
     * the deadline scheduler. Extend SagaFactory to register sagas of your own.
     */
    private function registerProcesses(): void
    {
        $this->app->singleton(SagaFactory::class, static function (Application $app): SagaFactory {
            $config = $app->make('config');
            $window = static function (string $name) use ($config): int {
                $days = $config->get('billing.windows.'.$name);

                return is_numeric($days) ? (int) $days : throw InvalidWindow::for($name, $days);
            };

            return SagaFactory::shipped([
                'payment' => $window('payment'),
                'authorization' => $window('authorization'),
                'direct_debit_confirmation' => $window('direct_debit_confirmation'),
                'chargeback_evidence' => $window('chargeback_evidence'),
                'refund_gateway' => $window('refund_gateway'),
            ]);
        });

        $this->app->singleton(EffectCodec::class);
        $this->app->singleton(DatabaseProcessStateStore::class, static fn (Application $app): DatabaseProcessStateStore => new DatabaseProcessStateStore(
            self::connection($app),
            $app->make(SagaFactory::class),
            $app->make(StateMappers::class),
            $app->make(EffectCodec::class),
        ));
        $this->app->alias(DatabaseProcessStateStore::class, ProcessStateStore::class);

        $this->app->singleton(DatabaseDeadlineScheduler::class, static fn (Application $app): DatabaseDeadlineScheduler => new DatabaseDeadlineScheduler(
            self::connection($app),
            $app->make(ClockInterface::class),
        ));
        $this->app->alias(DatabaseDeadlineScheduler::class, DeadlineScheduler::class);
    }

    /**
     * The chart of accounts named by `billing.ledger.chart`, the posting policies and the
     * placement posting that goes with the chart. Rebind any of them to post differently: for
     * example, bind PostingPolicies::withFallback() with your own payout bank routing.
     */
    private function registerLedger(): void
    {
        $this->app->singleton(ChartOfAccounts::class, static fn (Application $app): ChartOfAccounts => match (self::ledgerChart($app)) {
            'agency' => new AgencyChartOfAccounts,
            'agency_segregated' => new SegregatedAgencyChartOfAccounts(
                $app->bound(HoldingBasisRouting::class)
                    ? $app->make(HoldingBasisRouting::class)
                    : throw HoldingBasisNotBound::forSegregatedChart(),
            ),
            default => new DefaultChartOfAccounts,
        });
        $this->app->singleton(PostingPolicies::class, static fn (): PostingPolicies => PostingPolicies::default());
        $this->app->singleton(PlacementPolicy::class, DefaultPlacementPolicy::class);

        $this->app->bind(PlacementPosting::class, static function (Application $app): PlacementPosting {
            $name = self::ledgerChart($app);

            if ($name === 'default') {
                return $app->make(PolicyPlacementPosting::class);
            }

            if (! $app->bound(AgencyComponentsResolver::class)) {
                throw AgencyResolverNotBound::forChart($name);
            }

            $chart = $app->make(ChartOfAccounts::class);

            if (! $chart instanceof AgencyChart) {
                throw new LogicException("billing.ledger.chart is \"{$name}\", so the bound ".ChartOfAccounts::class.' must be an '.AgencyChart::class.'.');
            }

            return $app->make(AgencyPlacementPosting::class, ['chart' => $chart]);
        });
    }

    /**
     * The reactors the sagas rely on, tagged `billing.reactors`: opening each order's
     * allocation, driving its paid state, crediting top-ups, and posting to the ledger. Like the command bus they
     * dispatch through, they are built afresh on each resolve.
     */
    private function registerReactors(): void
    {
        $this->app->tag([OpenAllocations::class, DrivePaidState::class, CreditTopUps::class, PostToLedger::class], self::REACTORS_TAG);
    }

    /**
     * The relay and everything it delivers to: the projections, the reactors tagged
     * `billing.reactors`, and the sagas through the process runner. The applier and the
     * effect outbox are built afresh on each resolve, like the command bus they dispatch through.
     */
    private function registerDelivery(): void
    {
        $this->app->singleton(FactResolver::class);
        $this->app->singleton(ProcessRunner::class, static fn (Application $app): ProcessRunner => new ProcessRunner(
            $app->make(SagaFactory::class),
            $app->make(DatabaseProcessStateStore::class),
            $app->make(FactResolver::class),
            $app->make(TenantContext::class),
            $app->make(CorrelationContext::class),
        ));

        $this->app->bind(EffectApplier::class);
        $this->app->bind(EffectOutbox::class, static fn (Application $app): EffectOutbox => new EffectOutbox(
            self::connection($app),
            $app->make(EffectCodec::class),
            $app->make(EffectApplier::class),
            $app->make(TenantContext::class),
            $app->make(CorrelationContext::class),
            $app->make(LoggerInterface::class),
            $app->make(FailurePolicy::class),
            $app->make(EventDispatcher::class),
        ));

        $this->app->bind(BillingMessageConsumer::class, static function (Application $app): BillingMessageConsumer {
            $reactors = [];

            foreach ($app->tagged(self::REACTORS_TAG) as $reactor) {
                if ($reactor instanceof Reactor) {
                    $reactors[] = new ReactorRunner(self::connection($app), $app->make(TenantContext::class), $reactor);
                } elseif ($reactor instanceof MessageConsumer) {
                    $reactors[] = $reactor;
                }
            }

            return new BillingMessageConsumer(
                $app->make(ProjectionRunner::class),
                $app->make(ProcessRunner::class),
                $app->make(TenantContext::class),
                $app->make(CorrelationContext::class),
                ...$reactors,
            );
        });

        $this->app->bind(ParkedWork::class, static fn (Application $app): ParkedWork => new ParkedWork(
            self::connection($app),
            $app->make(LoggerInterface::class),
        ));

        $this->app->bind(FailurePolicy::class, static fn (Application $app): FailurePolicy => FailurePolicy::fromConfig($app->make('config')));

        $this->app->bind(Relay::class, static function (Application $app): Relay {
            $outbox = $app->make(OutboxRepository::class);

            if (! $outbox instanceof TenantStampedOutboxRepository) {
                throw new LogicException('The relay needs the package\'s own outbox repository, bound as '.OutboxRepository::class.'.');
            }

            return new Relay(
                $outbox,
                $app->make(BillingMessageConsumer::class),
                $app->make(FailurePolicy::class),
                $app->make(LoggerInterface::class),
                $app->make(EventDispatcher::class),
            );
        });
    }

    /**
     * The gateways from `billing.gateways`, read afresh on each
     * resolve, and the webhook ingestion and checkout services that use them.
     */
    private function registerGateways(): void
    {
        $this->app->bind(ConfiguredGatewayRegistry::class, static function (Application $app): ConfiguredGatewayRegistry {
            $gateways = $app->make('config')->get('billing.gateways');

            return new ConfiguredGatewayRegistry($app, is_array($gateways) ? $gateways : []);
        });
        $this->app->alias(ConfiguredGatewayRegistry::class, GatewayRegistry::class);

        $this->app->when([StreamWorkflows::class, WebhookIngestor::class, RefundPayment::class])
            ->needs(ConnectionInterface::class)
            ->give(static fn (Application $app): ConnectionInterface => self::connection($app));
    }

    /**
     * @return 'default'|'agency'|'agency_segregated'
     */
    private static function ledgerChart(Application $app): string
    {
        $chart = $app->make('config')->get('billing.ledger.chart');

        return match ($chart) {
            'default', null => 'default',
            'agency', 'agency_segregated' => $chart,
            default => throw InvalidLedgerChart::named($chart),
        };
    }

    /**
     * The clock named by `billing.clock.driver`: `carbon`, the default, or `brick`.
     */
    private static function clock(Application $app): ClockInterface
    {
        $driver = $app->make('config')->get('billing.clock.driver');

        return match ($driver) {
            'carbon', null => new CarbonClock,
            'brick' => new BrickClock,
            default => throw InvalidClockDriver::named($driver),
        };
    }

    private static function tenancyMode(Application $app): TenancyMode
    {
        return TenancyMode::fromConfig($app->make('config')->get('billing.tenancy.mode'));
    }

    /**
     * The connection every billing table lives on: billing.database.connection, or the
     * application's default connection when that is null.
     */
    private static function connection(Application $app): ConnectionInterface
    {
        $name = $app->make('config')->get('billing.database.connection');

        return $app->make(DatabaseManager::class)->connection(is_string($name) ? $name : null);
    }

    private static function path(string $relative): string
    {
        return dirname(__DIR__).'/'.$relative;
    }
}
