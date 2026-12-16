<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process;

use Brick\DateTime\Instant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Contracts\Process\StoredProcess;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\SuspendSettlement;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Laravel\Process\DatabaseProcessStateStore;
use JoelButcher\Billing\Laravel\Process\EffectApplier;
use JoelButcher\Billing\Laravel\Process\SagaFactory;
use JoelButcher\Billing\Laravel\Tests\Feature\Delivery\DeliveryTestCase;

final class EffectApplierTest extends DeliveryTestCase
{
    use ProcessFixtures;

    public function test_applying_a_reaction_twice_is_idempotent(): void
    {
        $this->place($this->draft('ord-1'));
        $this->relay();

        // A crash between saving and marking the message relayed: the same reaction is committed
        // again, with the same effect keys.
        $key = self::settlementKey('ord-1', 'tenant-1', 'corr-1');
        $store = $this->resolve(DatabaseProcessStateStore::class);
        $stored = $store->load($key)->unwrap();
        self::assertInstanceOf(StoredProcess::class, $stored);
        $replayed = self::placedSettlement($this->resolve(SagaFactory::class), $key, $this->placementEventId());
        $store->save($key, $replayed, $stored->version, $replayed->reaction())->unwrap();

        $this->drain();
        $this->drain();

        $deadlinesSet = array_filter($this->storedEvents(), static fn (array $e): bool => $e['event'] === 'billing.order.payment_deadline_set');
        self::assertCount(1, $deadlinesSet);
        self::assertSame(1, DB::table('billing_deadlines')->count());
    }

    public function test_a_caused_command_stamps_causation_on_the_events_it_produces(): void
    {
        $order = $this->draft('ord-1');
        $this->place($order);

        $applier = $this->resolve(EffectApplier::class);
        $this->as('tenant-1', 'corr-1', static fn () => $applier->applyOne(
            AddressedCommand::causedBy($order, new SuspendSettlement, 'expected-causation'),
            'effect-1',
        ));

        $events = $this->storedEvents();
        $last = end($events);

        self::assertIsArray($last);
        self::assertSame('billing.order.settlement_suspended', $last['event']);
        self::assertSame('expected-causation', $last['causation'], 'Without this the saga never accepts the fact and stalls.');
    }

    public function test_deadline_instructions_go_to_the_scheduler_addressed_to_their_process(): void
    {
        $process = new ProcessStateKey(OrderSettlementProcess::type(), TenantId::fromString('tenant-1'), CorrelationId::fromString('corr-1'), 'ord-1');
        $applier = $this->resolve(EffectApplier::class);

        $applier->applyOne(ScheduleDeadline::of($process, DeadlineId::fromString('deadline-1'), Instant::of(1_800_000_000)), 'effect-1');

        self::assertSame('ord-1', DB::table('billing_deadlines')->where('deadline_id', 'deadline-1')->value('process_scope'));

        $applier->applyOne(CancelDeadline::of(DeadlineId::fromString('deadline-1')), 'effect-2');

        self::assertNotNull(DB::table('billing_deadlines')->where('deadline_id', 'deadline-1')->value('cancelled_at'));
    }

    public function test_anything_else_is_published_as_a_laravel_event(): void
    {
        Event::fake([UnstorableNotification::class]);
        $notification = new UnstorableNotification(static fn (): null => null);

        $this->resolve(EffectApplier::class)->applyOne($notification, 'effect-1');

        Event::assertDispatched(UnstorableNotification::class, static fn (UnstorableNotification $sent): bool => $sent === $notification);
    }

    private function placementEventId(): string
    {
        $id = null;

        foreach (DB::table('billing_events')->orderBy('id')->pluck('payload') as $payload) {
            self::assertIsString($payload);
            $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $headers = $decoded['headers'] ?? [];
            self::assertIsArray($headers);

            if (($headers['__event_type'] ?? null) === 'billing.order.placed') {
                $id = $headers['__event_id'] ?? null;
            }
        }

        self::assertIsString($id);

        return $id;
    }
}
