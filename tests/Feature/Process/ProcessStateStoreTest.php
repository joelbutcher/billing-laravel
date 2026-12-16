<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process;

use Brick\DateTime\Instant;
use DateTimeImmutable;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\ConcurrentProcessModification;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Contracts\Process\SavedProcess;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Contracts\Process\StoredProcess;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Process\RefundProcess;
use JoelButcher\Billing\Laravel\Exceptions\MismatchedProcessKey;
use JoelButcher\Billing\Laravel\Exceptions\UnencodableEffect;
use JoelButcher\Billing\Laravel\Process\DatabaseProcessStateStore;
use JoelButcher\Billing\Laravel\Process\SagaFactory;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class ProcessStateStoreTest extends TestCase
{
    use ProcessFixtures;

    private DatabaseProcessStateStore $store;

    private SagaFactory $sagas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->resolve(DatabaseProcessStateStore::class);
        $this->sagas = $this->resolve(SagaFactory::class);
    }

    public function test_the_contract_is_bound_to_the_database_store(): void
    {
        self::assertInstanceOf(DatabaseProcessStateStore::class, $this->resolve(ProcessStateStore::class));
    }

    public function test_a_stale_expected_version_loses(): void
    {
        $key = self::settlementKey();
        $process = self::placedSettlement($this->sagas, $key);
        $other = self::placedSettlement($this->sagas, $key, 'evt-other');

        self::assertTrue($this->store->save($key, $process, ProcessStateStore::NEW_PROCESS, $process->reaction())->isOk());

        $this->store->save($key, $other, ProcessStateStore::NEW_PROCESS, $other->reaction())->match(
            err: static function (ConcurrentProcessModification $clash): void {
                self::assertSame(0, $clash->expectedVersion);
                self::assertSame(1, $clash->actualVersion);
            },
            ok: static fn () => self::fail('A stale write must be refused.'),
        );

        $this->store->save($key, $other, 5, $other->reaction())->match(
            err: static fn (ConcurrentProcessModification $clash) => self::assertSame(1, $clash->actualVersion),
            ok: static fn () => self::fail('A write quoting a version nobody read must be refused.'),
        );

        self::assertSame(2, $this->countStoredEffects($key), 'The losing writers must not have added effects.');
    }

    public function test_a_save_returns_the_next_version_and_chains(): void
    {
        $key = self::settlementKey();
        $process = self::placedSettlement($this->sagas, $key);

        $first = $this->store->save($key, $process, 0, $process->reaction())->unwrap();
        $second = $this->store->save($key, $process, $first->version, $process->reaction())->unwrap();

        self::assertInstanceOf(SavedProcess::class, $second);
        self::assertSame(1, $first->version);
        self::assertSame(2, $second->version);
        self::assertSame(2, $this->store->load($key)->unwrap()->version);
    }

    public function test_committing_the_same_reaction_twice_does_not_duplicate_effects(): void
    {
        $key = self::settlementKey();
        $process = self::placedSettlement($this->sagas, $key);
        $reaction = $process->reaction();

        $this->store->save($key, $process, 0, $reaction)->unwrap();
        DB::table('billing_process_effects')->where('ordinal', 0)->update(['applied_at' => now()]);
        $this->store->save($key, $process, 1, $reaction)->unwrap();

        self::assertSame($reaction->effects()->count(), $this->countStoredEffects($key), 'Effects must be keyed on EffectKey, never appended twice.');
        self::assertNotNull(DB::table('billing_process_effects')->where('ordinal', 0)->value('applied_at'), 'An effect committed again must keep its applied_at.');
    }

    public function test_state_and_effects_commit_together(): void
    {
        $key = self::settlementKey();
        $process = self::placedSettlement($this->sagas, $key);
        $reaction = ProcessReaction::forEvent($key, EventId::of(self::placement($key)))
            ->withCommand(OrderId::fromString('ord-1'), new SetPaymentDeadline(DeadlineId::fromString('deadline-1'), Instant::of(1_800_000_000)))
            ->withNotification(new UnstorableNotification(static fn (): null => null));

        try {
            $this->store->save($key, $process, 0, $reaction);
            self::fail('An effect that cannot be stored was accepted.');
        } catch (UnencodableEffect $e) {
            self::assertStringContainsString(UnstorableNotification::class, $e->getMessage());
        }

        self::assertSame(0, DB::table('billing_processes')->count(), 'The state must not land without its effects.');
        self::assertSame(0, DB::table('billing_process_effects')->count());
        self::assertTrue($this->store->load($key)->isNone());
    }

    public function test_state_survives_a_round_trip(): void
    {
        $key = self::settlementKey();
        $process = self::placedSettlement($this->sagas, $key);

        $this->store->save($key, $process, 0, $process->reaction())->unwrap();

        $stored = $this->store->load($key)->unwrap();

        self::assertInstanceOf(StoredProcess::class, $stored);
        self::assertSame(1, $stored->version);
        self::assertSame($process::class, $stored->process::class);
        self::assertEquals($process->state(), $stored->process->state());
    }

    public function test_an_effect_row_carries_its_display_columns(): void
    {
        $key = self::settlementKey();
        $process = self::placedSettlement($this->sagas, $key);

        $this->store->save($key, $process, 0, $process->reaction())->unwrap();

        $rows = DB::table('billing_process_effects')->orderBy('id')->get()->all();

        self::assertCount(2, $rows);
        self::assertEquals([
            'process_key' => $key->key(),
            'tenant_id' => 'tenant-1',
            'correlation_id' => 'corr-1',
            'ordinal' => 0,
            'kind' => 'command',
            'effect_class' => SetPaymentDeadline::class,
            'target' => 'ord-1',
            'causation' => null,
        ], self::only($rows[0], ['process_key', 'tenant_id', 'correlation_id', 'ordinal', 'kind', 'effect_class', 'target', 'causation']));
        self::assertSame('deadline', self::only($rows[1], ['kind'])['kind']);
        self::assertNull(self::only($rows[1], ['applied_at'])['applied_at']);
    }

    public function test_a_completed_process_is_marked_for_pruning(): void
    {
        $key = self::settlementKey();
        $process = self::placedSettlement($this->sagas, $key);

        $this->store->save($key, $process, 0, $process->reaction())->unwrap();

        $row = DB::table('billing_processes')->where('process_key', $key->key())->first();
        self::assertNotNull($row);
        self::assertFalse((bool) self::only($row, ['is_complete'])['is_complete']);
        self::assertNull(self::only($row, ['completed_at'])['completed_at']);
        self::assertEquals(['process_type' => 'order_settlement', 'tenant_id' => 'tenant-1', 'correlation_id' => 'corr-1', 'scope' => 'ord-1'], self::only($row, ['process_type', 'tenant_id', 'correlation_id', 'scope']));
    }

    public function test_saving_a_completed_process_records_when_it_completed(): void
    {
        $this->travelTo('2026-10-27 12:00:00');
        $key = self::settlementKey();
        $process = self::placedSettlement($this->sagas, $key);
        $this->store->save($key, $process, 0, $process->reaction())->unwrap();

        $deadline = $process->reaction()->deadlines()[0];
        self::assertInstanceOf(ScheduleDeadline::class, $deadline);
        $firing = new Message($deadline->firing(), [
            Header::EVENT_ID => $deadline->id()->toString(),
            Header::TIME_OF_RECORDING => new DateTimeImmutable('@1900000000')->format(Header::TIME_OF_RECORDING_FORMAT),
            MessageHeaders::TENANT_ID => $key->tenant->toString(),
            MessageHeaders::CORRELATION_ID => $key->correlation->toString(),
        ]);
        $process->handle(new ProcessInput($key, $firing, ProcessFacts::none()));
        self::assertFalse($process->isComplete(), 'A fired payment window waits for the order to expire.');
        $this->store->save($key, $process, 1, $process->reaction())->unwrap();

        $expired = new Message(new OrderExpired(Instant::of(1_900_000_000)), [
            Header::EVENT_ID => 'evt-expired',
            Header::AGGREGATE_ROOT_ID => OrderId::fromString('ord-1'),
            Header::TIME_OF_RECORDING => new DateTimeImmutable('@1900000001')->format(Header::TIME_OF_RECORDING_FORMAT),
            MessageHeaders::TENANT_ID => $key->tenant->toString(),
            MessageHeaders::CORRELATION_ID => $key->correlation->toString(),
        ]);
        $process->handle(new ProcessInput($key, $expired, ProcessFacts::none()));
        self::assertTrue($process->isComplete(), 'An expired order completes its settlement.');

        $this->travelTo('2026-10-28 09:30:00');
        $this->store->save($key, $process, 2, $process->reaction())->unwrap();

        $row = DB::table('billing_processes')->where('process_key', $key->key())->first();
        self::assertNotNull($row);
        self::assertTrue((bool) self::only($row, ['is_complete'])['is_complete']);
        $completedAt = self::only($row, ['completed_at'])['completed_at'];
        self::assertIsString($completedAt);
        self::assertStringStartsWith('2026-10-28 09:30:00', $completedAt);
    }

    public function test_scopes_in_lists_every_instance_under_a_workflow(): void
    {
        foreach (['ord-1', 'ord-2', 'ord-3'] as $order) {
            $this->saveFresh(self::settlementKey($order));
        }

        $this->saveFresh(self::settlementKey('ord-9', correlation: 'corr-other'));
        $this->saveFresh(self::settlementKey('ord-8', tenant: 'tenant-other'));
        $this->saveFresh(new ProcessStateKey(RefundProcess::type(), self::settlementKey()->tenant, self::settlementKey()->correlation, 'ref-1'));

        $scopes = $this->store->scopesIn(self::settlementKey()->withScope('anything'));
        sort($scopes);

        self::assertSame(['ord-1', 'ord-2', 'ord-3'], $scopes);
    }

    public function test_a_process_is_not_saved_under_another_type_s_key(): void
    {
        $key = self::settlementKey();
        $process = self::placedSettlement($this->sagas, $key);
        $refundKey = new ProcessStateKey(RefundProcess::type(), $key->tenant, $key->correlation, 'ref-1');

        $this->expectException(MismatchedProcessKey::class);

        $this->store->save($refundKey, $process, 0, $process->reaction());
    }

    private function saveFresh(ProcessStateKey $key): void
    {
        $process = $this->sagas->fresh($key->type);

        $this->store->save($key, $process, 0, ProcessReaction::forEvent($key, EventId::of(self::placement(self::settlementKey()))))->unwrap();
    }

    private function countStoredEffects(ProcessStateKey $key): int
    {
        return DB::table('billing_process_effects')->where('process_key', $key->key())->count();
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private static function only(object $row, array $columns): array
    {
        $values = (array) $row;
        $picked = [];

        foreach ($columns as $column) {
            $picked[$column] = $values[$column] ?? null;
        }

        if (isset($picked['ordinal']) && is_numeric($picked['ordinal'])) {
            $picked['ordinal'] = (int) $picked['ordinal'];
        }

        return $picked;
    }
}
