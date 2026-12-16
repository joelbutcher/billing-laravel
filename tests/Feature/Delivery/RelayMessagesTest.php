<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;

final class RelayMessagesTest extends DeliveryTestCase
{
    public function test_the_job_relays_everything_then_applies_effects_in_auto_mode(): void
    {
        $this->place($this->draft('ord-1'));

        $this->application()->call([new RelayMessages, 'handle']);

        self::assertSame(0, DB::table('billing_message_outbox')->where('consumed', false)->count());
        self::assertSame(1, DB::table('billing_processes')->count());
        Bus::assertDispatched(ApplyEffects::class);
    }

    public function test_the_job_leaves_effects_pending_in_manual_mode(): void
    {
        $this->application()['config']->set('billing.outbox.apply', 'manual');
        $this->place($this->draft('ord-1'));

        $this->application()->call([new RelayMessages, 'handle']);

        Bus::assertNotDispatched(ApplyEffects::class);
        self::assertSame(2, DB::table('billing_process_effects')->whereNull('applied_at')->count());
    }

    public function test_the_apply_effects_job_drains_the_outbox(): void
    {
        $this->place($this->draft('ord-1'));
        $this->relay();

        $this->application()->call([new ApplyEffects, 'handle']);

        self::assertSame(0, DB::table('billing_process_effects')->whereNull('applied_at')->count());
    }

    public function test_the_relay_command_relays_the_outbox(): void
    {
        $this->place($this->draft('ord-1'));

        $this->runCommand('billing:relay');

        self::assertSame(0, DB::table('billing_message_outbox')->where('consumed', false)->count());
    }

    public function test_the_relay_sweep_queues_a_drain_for_an_effect_whose_back_off_has_run_out(): void
    {
        $this->place($this->draft('ord-1'));
        $this->relay();

        // A failed attempt left the oldest effect backing off, and nothing new is relayed.
        DB::table('billing_process_effects')->update(['attempts' => 1, 'available_at' => now()->addSeconds(30)]);

        $this->runCommand('billing:relay');
        Bus::assertNotDispatched(ApplyEffects::class);

        $this->travel(31)->seconds();
        $this->runCommand('billing:relay');
        Bus::assertDispatched(ApplyEffects::class);
    }

    public function test_a_relay_already_running_elsewhere_is_left_to_finish(): void
    {
        $this->place($this->draft('ord-1'));
        $lock = Cache::lock('billing:relay', 60);
        self::assertTrue($lock->get());

        self::assertSame(0, $this->relay());

        $lock->release();
        // The three order events, then what the reactors recorded for the placement: the
        // allocation opening and the ledger's two accounts and its entry.
        self::assertSame(7, $this->relay());
    }

    public function test_the_job_waits_for_a_relay_running_elsewhere_and_then_relays(): void
    {
        $this->place($this->draft('ord-1'));

        // Another relay holds the lock and may already have read its last, empty batch. It lets
        // go a second later; the job must still deliver what this command recorded.
        self::assertTrue(Cache::lock('billing:relay', 1)->get());

        $this->application()->call([new RelayMessages, 'handle']);

        self::assertSame(0, DB::table('billing_message_outbox')->where('consumed', false)->count());
    }

    public function test_both_commands_are_scheduled_every_minute_without_overlapping(): void
    {
        $events = array_values(array_filter(
            $this->resolve(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'billing:'),
        ));

        self::assertCount(2, $events);

        foreach ($events as $event) {
            self::assertSame('* * * * *', $event->expression);
            self::assertTrue($event->withoutOverlapping);
        }
    }
}
