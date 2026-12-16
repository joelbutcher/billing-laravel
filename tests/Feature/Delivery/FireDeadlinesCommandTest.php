<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Exceptions\MalformedProcessState;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;

final class FireDeadlinesCommandTest extends DeliveryTestCase
{
    public function test_an_expired_payment_window_expires_the_order(): void
    {
        $this->place($this->draft('ord-1'));
        $this->relay();
        $this->drain();
        $this->relay();

        self::assertSame(OrderState::Placed->value, BillingOrder::query()->where('order_id', 'ord-1')->value('status'));

        $this->travel(6)->days();
        $this->runCommand('billing:fire-deadlines');
        self::assertNull(DB::table('billing_deadlines')->value('fired_at'), 'A deadline must not fire early.');

        $this->travel(2)->days();
        $this->runCommand('billing:fire-deadlines');
        $this->drain();
        $this->relay();

        self::assertSame(OrderState::Expired->value, BillingOrder::query()->where('order_id', 'ord-1')->value('status'));
        self::assertNotNull(DB::table('billing_deadlines')->value('fired_at'));
        Bus::assertDispatched(ApplyEffects::class);
    }

    public function test_a_deadline_fires_once_however_often_the_command_runs(): void
    {
        $this->place($this->draft('ord-1'));
        $this->relay();
        $this->drain();

        $this->travel(8)->days();
        $this->runCommand('billing:fire-deadlines');
        $this->runCommand('billing:fire-deadlines');

        self::assertSame(1, DB::table('billing_process_effects')->where('effect_class', 'JoelButcher\Billing\Core\Ordering\Command\ExpireOrder')->count());
    }

    public function test_a_failed_firing_still_queues_a_drain_for_the_firings_that_worked(): void
    {
        $this->place($this->draft('ord-1', correlation: 'corr-1'), correlation: 'corr-1');
        $this->place($this->draft('ord-2', correlation: 'corr-2'), correlation: 'corr-2');
        $this->relay();
        $this->drain();
        DB::table('billing_processes')->where('correlation_id', 'corr-1')->update(['state' => '{"not":"a settlement"}']);

        $this->travel(8)->days();

        try {
            $pending = $this->artisan('billing:fire-deadlines');
            self::assertInstanceOf(PendingCommand::class, $pending);
            $pending->run();
            self::fail('A firing whose saga cannot be loaded was swallowed.');
        } catch (MalformedProcessState) {
        }

        self::assertSame(1, DB::table('billing_deadlines')->whereNotNull('fired_at')->count(), 'The healthy deadline must still fire.');
        self::assertSame([ExpireOrder::class], $this->pendingEffectClasses());
        Bus::assertDispatched(ApplyEffects::class);
    }

    public function test_the_tenant_option_fires_only_that_tenants_deadlines(): void
    {
        $this->place($this->draft('ord-1', tenant: 'tenant-1', correlation: 'corr-1'), tenant: 'tenant-1', correlation: 'corr-1');
        $this->place($this->draft('ord-2', tenant: 'tenant-2', correlation: 'corr-2'), tenant: 'tenant-2', correlation: 'corr-2');
        $this->relay();
        $this->drain();

        $this->travel(8)->days();
        $this->runCommand('billing:fire-deadlines --tenant=tenant-2');

        self::assertSame(['tenant-2'], DB::table('billing_deadlines')->whereNotNull('fired_at')->pluck('tenant_id')->all());
        self::assertSame(1, DB::table('billing_deadlines')->where('tenant_id', 'tenant-1')->whereNull('fired_at')->count());
        self::assertSame([ExpireOrder::class], $this->pendingEffectClasses('tenant-2'));
        self::assertSame([], $this->pendingEffectClasses('tenant-1'));
    }

    public function test_an_empty_tenant_option_fires_nothing(): void
    {
        $this->place($this->draft('ord-1'));
        $this->relay();
        $this->drain();

        $this->travel(8)->days();
        $pending = $this->artisan('billing:fire-deadlines', ['--tenant' => '']);
        self::assertInstanceOf(PendingCommand::class, $pending);
        $pending->assertFailed()->run();

        self::assertSame(0, DB::table('billing_deadlines')->whereNotNull('fired_at')->count());
    }

    public function test_manual_mode_leaves_the_effects_for_the_caller_to_drain(): void
    {
        $this->application()['config']->set('billing.outbox.apply', 'manual');

        $this->runCommand('billing:fire-deadlines');

        Bus::assertNotDispatched(ApplyEffects::class);
    }
}
