<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\CancelOrder;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Core\Process\Notification\FallbackPaymentMethodRequested;
use JoelButcher\Billing\Laravel\Delivery\Events\EffectParked;
use JoelButcher\Billing\Laravel\Process\EffectCodec;
use JoelButcher\Billing\Laravel\Process\EffectOutbox;
use JoelButcher\Billing\Laravel\Tests\Feature\Commands\RecordingLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;

final class EffectOutboxTest extends DeliveryTestCase
{
    use MultiTenant;

    public function test_manual_mode_applies_one_effect_per_step_and_only_for_the_given_tenant(): void
    {
        $this->place($this->draft('ord-a', 'tenant-1', 'corr-a'), 'tenant-1', 'corr-a');
        $this->place($this->draft('ord-b', 'tenant-2', 'corr-b'), 'tenant-2', 'corr-b');
        $this->relay();

        $t1 = $this->pendingEffectIds('tenant-1');
        $t2 = $this->pendingEffectIds('tenant-2');
        self::assertCount(2, $t1);
        self::assertCount(2, $t2);

        $outbox = $this->resolve(EffectOutbox::class);
        $applied = $outbox->applyNext(TenantId::fromString('tenant-1'));

        self::assertSame($t1[0], $applied->unwrap());
        self::assertSame([$t1[1]], $this->pendingEffectIds('tenant-1'));
        self::assertSame($t2, $this->pendingEffectIds('tenant-2'), 'Another tenant\'s effects must be untouched.');

        $deadlinesSet = array_values(array_filter($this->storedEvents(), static fn (array $e): bool => $e['event'] === 'billing.order.payment_deadline_set'));
        self::assertCount(1, $deadlinesSet);
        self::assertSame('ord-a', $deadlinesSet[0]['stream']);
        self::assertSame('tenant-1', $deadlinesSet[0]['tenant']);
        self::assertSame('corr-a', $deadlinesSet[0]['correlation']);

        self::assertTrue($outbox->applyNext(TenantId::fromString('tenant-1'))->isSome());
        self::assertTrue($outbox->applyNext(TenantId::fromString('tenant-1'))->isNone());
        self::assertSame($t2, $this->pendingEffectIds('tenant-2'));
    }

    public function test_draining_applies_every_tenant_s_effects_in_decision_order(): void
    {
        $this->place($this->draft('ord-a', 'tenant-1', 'corr-a'), 'tenant-1', 'corr-a');
        $this->place($this->draft('ord-b', 'tenant-2', 'corr-b'), 'tenant-2', 'corr-b');
        $this->relay();

        self::assertSame(4, $this->drain());
        self::assertSame([], $this->pendingEffectIds('tenant-1'));
        self::assertSame([], $this->pendingEffectIds('tenant-2'));
        self::assertSame(2, DB::table('billing_deadlines')->count());
        self::assertSame(0, $this->drain());
    }

    public function test_a_failing_effect_is_parked_and_holds_back_only_its_own_process(): void
    {
        $this->failFast();
        Event::fake([EffectParked::class]);

        // Two orders of one tenant, each with its own settlement process.
        $this->place($this->draft('ord-a', 'tenant-1', 'corr-a'), 'tenant-1', 'corr-a');
        $this->place($this->draft('ord-b', 'tenant-1', 'corr-b'), 'tenant-1', 'corr-b');
        $this->place($this->draft('ord-c', 'tenant-2', 'corr-c'), 'tenant-2', 'corr-c');
        $this->relay();

        [$first, $second] = $this->pendingEffectIds('tenant-1');
        DB::table('billing_process_effects')->where('id', $first)->update(['effect' => self::undecodable()]);

        $outbox = $this->resolve(EffectOutbox::class);
        $outbox->drain();

        $parked = (array) DB::table('billing_process_effects')->where('id', $first)->first();
        self::assertNull($parked['applied_at']);
        self::assertNotNull($parked['parked_at']);
        self::assertSame(3, self::int($parked['attempts']));
        self::assertIsString($parked['last_error']);
        self::assertStringContainsString("Effect row {$first}", $parked['last_error']);
        self::assertStringContainsString(SetPaymentDeadline::class, $parked['last_error']);

        self::assertSame([$first, $second], $this->pendingEffectIds('tenant-1'), 'The rest of its process waits behind it.');
        self::assertSame(0, self::int(DB::table('billing_process_effects')->where('id', $second)->value('attempts')));
        self::assertSame([], $this->pendingEffectIds('tenant-2'), 'Another tenant is applied.');
        self::assertSame(2, DB::table('billing_deadlines')->count(), 'Another process of the same tenant is applied.');
        self::assertCount(3, $outbox->failures());

        Event::assertDispatchedTimes(EffectParked::class, 1);
        Event::assertDispatched(EffectParked::class, static fn (EffectParked $event): bool => $event->id === $first
            && $event->tenantId === 'tenant-1'
            && $event->effectClass === SetPaymentDeadline::class
            && $event->attempts === 3);
    }

    public function test_a_parked_effect_released_for_retry_is_applied_before_the_rest_of_its_process(): void
    {
        $this->failFast();

        $this->place($this->draft('ord-a', 'tenant-1', 'corr-a'), 'tenant-1', 'corr-a');
        $this->relay();

        [$first, $second] = $this->pendingEffectIds('tenant-1');
        $original = DB::table('billing_process_effects')->where('id', $first)->value('effect');
        DB::table('billing_process_effects')->where('id', $first)->update(['effect' => self::undecodable()]);
        $this->resolve(EffectOutbox::class)->drain();

        // Parked, it is not tried again on its own.
        self::assertSame(0, $this->resolve(EffectOutbox::class)->drain());

        DB::table('billing_process_effects')->where('id', $first)->update(['effect' => $original]);
        $this->runCommand("billing:retry effect {$first}");

        self::assertSame(2, $this->drain());
        self::assertSame([], $this->pendingEffectIds('tenant-1'));
        self::assertSame(1, DB::table('billing_deadlines')->count());

        $events = array_column($this->storedEvents(), 'event');
        self::assertContains('billing.order.payment_deadline_set', $events);
    }

    public function test_the_next_due_tenant_passes_over_one_whose_effects_are_all_held(): void
    {
        $this->failFast();

        $this->place($this->draft('ord-a', 'tenant-1', 'corr-a'), 'tenant-1', 'corr-a');
        $this->place($this->draft('ord-b', 'tenant-2', 'corr-b'), 'tenant-2', 'corr-b');
        $this->relay();

        $outbox = $this->resolve(EffectOutbox::class);
        $due = $outbox->nextDueTenant();
        self::assertNotNull($due);
        self::assertSame('tenant-1', $due->toString(), 'Oldest first while nothing is held.');

        [$first] = $this->pendingEffectIds('tenant-1');
        DB::table('billing_process_effects')->where('id', $first)->update(['effect' => self::undecodable()]);
        $outbox->applyNext(TenantId::fromString('tenant-1'));
        $outbox->applyNext(TenantId::fromString('tenant-1'));
        $outbox->applyNext(TenantId::fromString('tenant-1'));
        self::assertNotNull(DB::table('billing_process_effects')->where('id', $first)->value('parked_at'));

        // Tenant 1 still has the oldest pending effects, but none may be applied now.
        $due = $outbox->nextDueTenant();
        self::assertNotNull($due);
        self::assertSame('tenant-2', $due->toString());

        DB::table('billing_process_effects')->where('tenant_id', 'tenant-2')->update(['applied_at' => now()]);
        self::assertNull($outbox->nextDueTenant());
    }

    public function test_a_failed_attempt_rolls_back_what_it_wrote(): void
    {
        $this->failFast();

        $codec = $this->resolve(EffectCodec::class);
        $notification = new FallbackPaymentMethodRequested(OrderId::fromString('ord-a'), Money::of('10.00', 'GBP'), Instant::of(1_800_000_000));
        DB::table('billing_process_effects')->insert([
            'effect_key' => 'order_settlement:corr-a:evt-1:0',
            'process_key' => 'order_settlement:tenant-1:corr-a',
            'tenant_id' => 'tenant-1',
            'correlation_id' => 'corr-a',
            'ordinal' => 0,
            'kind' => 'notification',
            'effect_class' => FallbackPaymentMethodRequested::class,
            'effect' => $codec->encode($notification),
            'created_at' => now(),
        ]);

        Event::listen(FallbackPaymentMethodRequested::class, static function (): void {
            DB::table('billing_idempotency_keys')->insert(['key' => 'written-before-failing', 'tenant_id' => 'tenant-1', 'claimed_at' => now()]);

            throw new RuntimeException('listener failed after writing');
        });

        $outbox = $this->resolve(EffectOutbox::class);
        self::assertTrue($outbox->applyNext(TenantId::fromString('tenant-1'))->isSome());

        self::assertSame(0, DB::table('billing_idempotency_keys')->count(), 'The failed attempt\'s own write is rolled back.');
        self::assertSame(1, self::int(DB::table('billing_process_effects')->value('attempts')), 'The failure itself is recorded.');
        self::assertStringContainsString('listener failed after writing', self::string(DB::table('billing_process_effects')->value('last_error')));
        self::assertInstanceOf(RuntimeException::class, $outbox->failures()[0]);
    }

    public function test_a_command_the_aggregate_refuses_is_set_aside_and_the_drain_carries_on(): void
    {
        $logger = new RecordingLogger;
        $this->application()->instance(LoggerInterface::class, $logger);

        $this->place($this->draft('ord-a', 'tenant-1', 'corr-a'), 'tenant-1', 'corr-a');
        $this->place($this->draft('ord-b', 'tenant-2', 'corr-b'), 'tenant-2', 'corr-b');
        $this->relay();
        $this->drain();

        // Cancelled before the relay tells its saga, so the saga still holds the payment deadline.
        $this->send(new CancelOrder, OrderId::fromString('ord-a'), 'tenant-1', 'corr-a');

        $this->travel(8)->days();
        $this->runCommand('billing:fire-deadlines');
        self::assertSame([ExpireOrder::class], $this->pendingEffectClasses('tenant-1'));
        self::assertSame([ExpireOrder::class], $this->pendingEffectClasses('tenant-2'));

        self::assertSame(2, $this->drain());
        self::assertSame([], $this->pendingEffectClasses());

        $refused = DB::table('billing_process_effects')->where('tenant_id', 'tenant-1')->where('effect_class', ExpireOrder::class)->first();
        self::assertNotNull($refused);
        $refused = (array) $refused;
        self::assertNotNull($refused['applied_at']);
        self::assertIsString($refused['refusal']);
        self::assertStringContainsString('Cannot expire an order in the cancelled state', $refused['refusal']);
        self::assertNull(DB::table('billing_process_effects')->where('tenant_id', 'tenant-2')->where('effect_class', ExpireOrder::class)->value('refusal'));

        $expired = array_values(array_filter($this->storedEvents(), static fn (array $e): bool => $e['event'] === 'billing.order.expired'));
        self::assertCount(1, $expired);
        self::assertSame('ord-b', $expired[0]['stream']);

        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
        self::assertSame($refused['id'], $logger->records[0]['context']['effect_id']);
        self::assertSame(ExpireOrder::class, $logger->records[0]['context']['effect_class']);
        self::assertSame('tenant-1', $logger->records[0]['context']['tenant_id']);
        self::assertSame('corr-a', $logger->records[0]['context']['correlation_id']);
        self::assertSame('ord-a', $logger->records[0]['context']['target']);
    }

    /**
     * An effect whose class is gone, as after a deploy that removed it.
     */
    private static function undecodable(): string
    {
        return base64_encode('O:26:"Gone\\Since\\The\\Last\\Deploy":0:{}');
    }

    /**
     * Three attempts and no back-off, so a test reaches the parking in one drain.
     */
    private function failFast(): void
    {
        $this->application()['config']->set('billing.failures', ['max_attempts' => 3, 'backoff_seconds' => 0, 'max_backoff_seconds' => 0]);
    }

    /**
     * @return list<int>
     */
    private function pendingEffectIds(string $tenant): array
    {
        return array_values(array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            DB::table('billing_process_effects')->where('tenant_id', $tenant)->whereNull('applied_at')->orderBy('id')->pluck('id')->all(),
        ));
    }
}
