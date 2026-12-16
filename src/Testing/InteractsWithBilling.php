<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Testing;

use Closure;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\SettlementPhase;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Context\TenantResolver;
use JoelButcher\Billing\Laravel\Delivery\Relay;
use JoelButcher\Billing\Laravel\EventSourcing\MessageStoreFactory;
use JoelButcher\Billing\Laravel\Exceptions\BillingDidNotSettle;
use JoelButcher\Billing\Laravel\Process\DatabaseProcessStateStore;
use JoelButcher\Billing\Laravel\Process\EffectOutbox;
use JoelButcher\Billing\Laravel\Process\State\StateMappers;
use PHPUnit\Framework\Assert;
use Psl\Json;
use Psl\Type;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * Test helpers for an application built on the adapter: run billing's delivery by hand, and
 * assert on what it recorded and decided.
 *
 * Fake the delivery jobs so nothing runs behind the test's back, then settle() after each step:
 *
 * ```php
 * use InteractsWithBilling;
 *
 * Bus::fake([RelayMessages::class, ApplyEffects::class]);
 *
 * $card = FakeCardProvider::register($this->app);
 * $payment = $chargeCard->charge($order, $amount, $card->provider(), $token)->unwrap();
 * $card->succeed($payment);
 * $this->settle();
 *
 * $this->assertRecorded('billing.order.marked_paid');
 * $this->assertNoOpenSagas();
 * ```
 *
 * The assertions read every tenant's rows, or only one tenant's after withBillingTenant().
 */
trait InteractsWithBilling
{
    private ?TenantId $billingTenant = null;

    /**
     * The sagas that never complete: they follow a payment for as long as it can be disputed or
     * refunded, and a lender's advance for as long as the lender can take any of it back.
     *
     * @var list<non-empty-string>
     */
    private static array $lifelongSagas = ['chargeback', 'lender_advance_return', 'prepayment_chargeback', 'refund_coordination'];

    /**
     * Scopes the assertions and applyNextEffect() to the tenant, runs inBillingContext() as it,
     * and makes every request in the test resolve to it.
     */
    protected function withBillingTenant(TenantId $tenant): static
    {
        $this->billingTenant = $tenant;

        Container::getInstance()->instance(TenantResolver::class, new readonly class($tenant) implements TenantResolver
        {
            public function __construct(private TenantId $tenant) {}

            public function resolve(Request $request): TenantId
            {
                return $this->tenant;
            }
        });

        return $this;
    }

    /**
     * Runs the work as the billing tenant (the single tenant unless withBillingTenant() set one)
     * and inside a workflow: the given correlation, or a fresh one.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    protected function inBillingContext(Closure $work, ?CorrelationId $correlation = null): mixed
    {
        $container = Container::getInstance();
        $tenants = $container->make(TenantContext::class);
        $correlations = $container->make(CorrelationContext::class);

        return $tenants->within(
            $this->billingTenant ?? $tenants->current(),
            static fn () => $correlations->within(
                $correlation ?? CorrelationId::fromString($container->make(IdGenerator::class)->ulid()),
                $work,
            ),
        );
    }

    /**
     * Relays every pending message to the projections, reactors and sagas.
     *
     * @return int how many messages were relayed
     */
    protected function relay(): int
    {
        $relay = Container::getInstance()->make(Relay::class);
        $total = 0;

        while (($relayed = $relay->relayBatch()) > 0) {
            $total += $relayed;
        }

        self::rethrowFirstFailure($relay->failures());

        return $total;
    }

    /**
     * Applies the oldest pending effect of the tenant: the given one, the billing tenant, or else
     * the tenant whose effect may be applied now and has waited longest. A parked effect, or one
     * backing off after a failure, is passed over along with what waits behind it.
     *
     * @return Option<int> the applied effect's row id, or None when nothing may be applied now
     */
    protected function applyNextEffect(?TenantId $tenant = null): Option
    {
        $outbox = Container::getInstance()->make(EffectOutbox::class);
        $tenant ??= $this->billingTenant ?? $outbox->nextDueTenant();

        if ($tenant === null) {
            return None();
        }

        $applied = $outbox->applyNext($tenant);

        self::rethrowFirstFailure($outbox->failures());

        return $applied;
    }

    /**
     * Relays and drains, round after round, until a round finds nothing to do.
     *
     * @throws BillingDidNotSettle after 50 rounds, naming what the last round queued and decided
     */
    protected function settle(): void
    {
        $container = Container::getInstance();
        $relay = $container->make(Relay::class);
        $outbox = $container->make(EffectOutbox::class);
        $rounds = 50;
        $messagesBefore = 0;
        $effectsBefore = 0;

        for ($round = 0; $round < $rounds; $round++) {
            $messagesBefore = $this->highestId(MessageStoreFactory::OUTBOX_TABLE);
            $effectsBefore = $this->highestId(DatabaseProcessStateStore::EFFECTS_TABLE);

            $handled = $relay->relayBatch() + $outbox->drain();

            self::rethrowFirstFailure([...$relay->failures(), ...$outbox->failures()]);

            if ($handled === 0) {
                return;
            }
        }

        throw BillingDidNotSettle::after(
            $rounds,
            $this->queuedEventNamesAfter($messagesBefore),
            $this->decidedEffectClassesAfter($effectsBefore),
        );
    }

    /**
     * A message or effect that fails is recorded and retried later rather than thrown, which is
     * right for a worker and wrong for a test: rethrow the first failure, so the test fails on it.
     *
     * @param  list<\Throwable>  $failures
     */
    private static function rethrowFirstFailure(array $failures): void
    {
        if ($failures !== []) {
            throw $failures[0];
        }
    }

    /**
     * Asserts that an event of this name was recorded and, given $where, that one of them matches.
     *
     * @param  non-empty-string  $eventName  the stored name, such as `billing.order.marked_paid`
     * @param  (callable(object, string, Message): bool)|null  $where  given the event, its stream id and its message
     */
    protected function assertRecorded(string $eventName, ?callable $where = null): void
    {
        $named = Vec\filter($this->billingMessages(), static fn (array $recorded): bool => $recorded['name'] === $eventName);

        Assert::assertNotSame([], $named, "No {$eventName} event was recorded.");

        if ($where === null) {
            return;
        }

        foreach ($named as $recorded) {
            if ($where($recorded['message']->payload(), $recorded['stream'], $recorded['message'])) {
                return;
            }
        }

        Assert::fail(count($named)." {$eventName} event(s) were recorded, and none matched.");
    }

    /**
     * @param  non-empty-string  $eventName
     */
    protected function assertNotRecorded(string $eventName): void
    {
        $named = Vec\filter($this->billingMessages(), static fn (array $recorded): bool => $recorded['name'] === $eventName);

        Assert::assertSame([], $named, count($named)." {$eventName} event(s) were recorded.");
    }

    /**
     * Asserts that a saga's effect of this class was applied: a command (by the command's class),
     * a notification, or a deadline effect. A command its aggregate refused does not count.
     *
     * @param  class-string  $effectClass
     */
    protected function assertEffectApplied(string $effectClass): void
    {
        $applied = $this->billingQuery(DatabaseProcessStateStore::EFFECTS_TABLE)
            ->whereNotNull('applied_at')
            ->whereNull('refusal')
            ->orderBy('id')
            ->pluck('effect_class')
            ->all();

        Assert::assertContains($effectClass, $applied, "No {$effectClass} effect was applied.");
    }

    /**
     * Asserts that every saga that can complete has completed, or is resting with nothing left to do.
     *
     * The chargeback and refund sagas follow a payment for its whole life, because it can be
     * disputed or refunded again, and an advance's return saga follows the advance in the same way.
     * They never complete and are not counted.
     *
     * An `order_settlement` whose order has been paid is not counted either, as long as it holds no
     * money it has yet to account for. It stays open until the order is completed, refunded,
     * expired or cancelled, so that a payment taken after a chargeback or a clawback still reaches
     * the order, but it has nothing to do until then. To see it close, complete the order with
     * `FulfilOrder` and settle(). This assertion says nothing about whether the order is paid
     * now: assert that with assertRecorded().
     *
     * Name any other saga that legitimately stays open in $except by its process type: the
     * `auth_capture` saga of a hold still waiting for its capture, say.
     *
     * @param  list<non-empty-string>  $except  further process types allowed to stay open
     */
    protected function assertNoOpenSagas(?TenantId $tenant = null, array $except = []): void
    {
        $query = $this->billingQuery(DatabaseProcessStateStore::PROCESSES_TABLE, $tenant)
            ->whereNull('completed_at')
            ->whereNotIn('process_type', [...self::$lifelongSagas, ...$except]);

        $rows = Vec\filter(
            $query->orderBy('process_type')->get(['process_type', 'correlation_id', 'scope', 'state'])->all(),
            fn (mixed $row): bool => ! $this->isRestingSettlement($row),
        );

        $open = Vec\map(
            $rows,
            static function (mixed $row): string {
                /** @var object{process_type: string, correlation_id: string, scope: ?string} $row */
                return "{$row->process_type} ({$row->correlation_id}".($row->scope === null ? '' : ", {$row->scope}").')';
            },
        );

        Assert::assertSame([], $open, 'These sagas are still open: '.implode(', ', $open).'.');
    }

    /**
     * True for an order settlement that is following a paid order and holds nothing unaccounted for.
     */
    private function isRestingSettlement(mixed $row): bool
    {
        /** @var object{process_type: string, state: string} $row */
        if ($row->process_type !== OrderSettlementProcess::type()->toString()) {
            return false;
        }

        $data = Type\dict(Type\array_key(), Type\mixed())->coerce(Json\decode($row->state));
        $state = Container::getInstance()->make(StateMappers::class)->fromArray(OrderSettlementState::class, $data);

        return $state->phase === SettlementPhase::Paid && ! $state->isHoldingFunding();
    }

    /**
     * Every stored message in recording order, with its stored event name and stream id.
     *
     * @return list<array{name: string, stream: string, message: Message}>
     */
    private function billingMessages(): array
    {
        $serializer = Container::getInstance()->make(MessageSerializer::class);

        return Vec\map(
            $this->billingQuery(MessageStoreFactory::EVENTS_TABLE)->orderBy('id')->pluck('payload')->all(),
            static function (mixed $payload) use ($serializer): array {
                /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $stored */
                $stored = Json\decode(is_string($payload) ? $payload : '');
                $name = $stored['headers'][Header::EVENT_TYPE] ?? '';
                $stream = $stored['headers'][Header::AGGREGATE_ROOT_ID] ?? '';

                return [
                    'name' => is_string($name) ? $name : '',
                    'stream' => is_string($stream) ? $stream : '',
                    'message' => $serializer->unserializePayload($stored),
                ];
            },
        );
    }

    /**
     * @return list<string>
     */
    private function queuedEventNamesAfter(int $id): array
    {
        $names = [];

        foreach ($this->billingQuery(MessageStoreFactory::OUTBOX_TABLE)->where('id', '>', $id)->orderBy('id')->pluck('payload')->all() as $payload) {
            $decoded = is_string($payload) ? Json\decode($payload) : null;
            $headers = is_array($decoded) && is_array($decoded['headers'] ?? null) ? $decoded['headers'] : [];
            $name = $headers[Header::EVENT_TYPE] ?? null;
            $names[is_string($name) ? $name : 'an unnamed message'] = true;
        }

        return Vec\keys($names);
    }

    /**
     * @return list<string>
     */
    private function decidedEffectClassesAfter(int $id): array
    {
        $classes = $this->billingQuery(DatabaseProcessStateStore::EFFECTS_TABLE)->where('id', '>', $id)->orderBy('id')->pluck('effect_class')->all();

        return Vec\values(array_unique(Vec\map($classes, static fn (mixed $class): string => is_string($class) ? $class : '')));
    }

    private function highestId(string $table): int
    {
        $id = $this->billingConnection()->table($table)->max('id');

        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * A query on a billing table, scoped to the tenant given, else to the billing tenant.
     */
    private function billingQuery(string $table, ?TenantId $tenant = null): Builder
    {
        $query = $this->billingConnection()->table($table);
        $tenant ??= $this->billingTenant;

        return $tenant === null ? $query : $query->where('tenant_id', $tenant->toString());
    }

    private function billingConnection(): ConnectionInterface
    {
        $container = Container::getInstance();
        $name = $container->make('config')->get('billing.database.connection');

        return $container->make(DatabaseManager::class)->connection(is_string($name) ? $name : null);
    }
}
