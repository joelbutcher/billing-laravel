<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;
use JoelButcher\Billing\Laravel\Delivery\ParkedWork;
use JoelButcher\Billing\Laravel\Process\EffectOutbox;
use JoelButcher\Billing\Laravel\Tests\Feature\Commands\RecordingLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * billing:parked, billing:retry, billing:discard and billing:status, over a parked effect.
 */
final class OperatorCommandsTest extends DeliveryTestCase
{
    use MultiTenant {
        defineEnvironment as multiTenantEnvironment;
    }

    private int $parked;

    protected function setUp(): void
    {
        parent::setUp();

        $this->place($this->draft('ord-a', 'tenant-1', 'corr-a'), 'tenant-1', 'corr-a');
        $this->relay();

        $first = DB::table('billing_process_effects')->orderBy('id')->value('id');
        self::assertIsNumeric($first);
        $this->parked = (int) $first;

        DB::table('billing_process_effects')->where('id', $this->parked)->update(['effect' => base64_encode('O:26:"Gone\\Since\\The\\Last\\Deploy":0:{}')]);
        $this->resolve(EffectOutbox::class)->drain();
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $this->multiTenantEnvironment($app);

        $app['config']->set('billing.failures', ['max_attempts' => 2, 'backoff_seconds' => 0, 'max_backoff_seconds' => 0]);
    }

    public function test_billing_parked_lists_what_is_parked_and_shows_one_in_full(): void
    {
        $this->artisanCommand('billing:parked')
            ->expectsOutputToContain(SetPaymentDeadline::class)
            ->expectsOutputToContain('1 parked. Fix the cause, then run billing:retry.')
            ->assertSuccessful()
            ->run();

        $this->artisanCommand('billing:parked --tenant=tenant-2')
            ->expectsOutputToContain('Nothing is parked.')
            ->assertSuccessful()
            ->run();

        $this->artisanCommand("billing:parked effect {$this->parked}")
            ->expectsOutputToContain("Effect row {$this->parked}")
            ->assertSuccessful()
            ->run();

        $this->artisanCommand('billing:parked effect 999999')->assertFailed()->run();
        $this->artisanCommand('billing:parked banana 1')->assertFailed()->run();
    }

    public function test_billing_retry_releases_one_row_or_all_and_queues_the_relay_and_drain(): void
    {
        $this->artisanCommand("billing:retry effect {$this->parked}")->assertSuccessful()->run();

        $row = (array) DB::table('billing_process_effects')->where('id', $this->parked)->first();
        self::assertNull($row['parked_at']);
        self::assertSame(0, self::int($row['attempts']));
        self::assertIsString($row['last_error'], 'The last error stays until it succeeds.');
        Bus::assertDispatched(RelayMessages::class);
        Bus::assertDispatched(ApplyEffects::class);

        $this->artisanCommand("billing:retry effect {$this->parked}")->assertFailed()->run();

        $this->resolve(EffectOutbox::class)->drain();
        self::assertNotNull(DB::table('billing_process_effects')->where('id', $this->parked)->value('parked_at'));

        $this->artisanCommand('billing:retry --all')->expectsOutputToContain('Released 1 for retry.')->assertSuccessful()->run();
        self::assertSame([], $this->resolve(ParkedWork::class)->parked());
    }

    public function test_billing_discard_gives_up_on_a_row_records_why_and_releases_what_it_held_back(): void
    {
        $logger = new RecordingLogger;
        $this->application()->instance(LoggerInterface::class, $logger);

        $this->artisanCommand("billing:discard effect {$this->parked} --reason='class removed in 2.0'")
            ->expectsConfirmation("Discard effect {$this->parked}? It will never be applied, and its saga will wait for an outcome that never comes.", 'no')
            ->expectsOutputToContain('Nothing was discarded.')
            ->assertSuccessful()
            ->run();
        self::assertNull(DB::table('billing_process_effects')->where('id', $this->parked)->value('applied_at'));

        $this->artisanCommand("billing:discard effect {$this->parked} --reason='class removed in 2.0' --force")->assertSuccessful()->run();

        $row = (array) DB::table('billing_process_effects')->where('id', $this->parked)->first();
        self::assertNotNull($row['applied_at']);
        self::assertSame('Discarded by an operator: class removed in 2.0', $row['refusal']);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);

        // What it held back goes ahead without it.
        self::assertSame(1, $this->drain());
        self::assertSame(0, DB::table('billing_process_effects')->whereNull('applied_at')->count());

        $this->artisanCommand("billing:discard effect {$this->parked} --force")->assertFailed()->run();
    }

    public function test_billing_discard_of_a_message_marks_it_consumed_and_keeps_its_error(): void
    {
        DB::table('billing_message_outbox')->orderBy('id')->limit(1)->update(['consumed' => false, 'parked_at' => now(), 'last_error' => 'RuntimeException: boom']);
        $id = DB::table('billing_message_outbox')->whereNotNull('parked_at')->value('id');
        self::assertIsNumeric($id);

        $this->artisanCommand("billing:discard message {$id} --force")->assertSuccessful()->run();

        $row = (array) DB::table('billing_message_outbox')->where('id', $id)->first();
        self::assertTrue((bool) $row['consumed']);
        self::assertSame("Discarded by an operator.\nRuntimeException: boom", $row['last_error']);
    }

    public function test_billing_status_reports_the_backlog_and_can_fail_while_anything_is_parked(): void
    {
        $this->travel(90)->seconds();

        $status = $this->resolve(ParkedWork::class)->status();
        self::assertSame(['pending' => 0, 'backing_off' => 0, 'parked' => 0, 'oldest_age_seconds' => null], $status['messages']);
        self::assertSame(2, $status['effects']['pending']);
        self::assertSame(1, $status['effects']['parked']);
        self::assertSame(0, $status['effects']['backing_off']);
        self::assertGreaterThanOrEqual(90, $status['effects']['oldest_age_seconds']);

        $this->artisanCommand('billing:status')->expectsOutputToContain('Effects (drain)')->assertSuccessful()->run();
        $this->artisanCommand('billing:status --json')->expectsOutputToContain('"parked":1')->assertSuccessful()->run();
        $this->artisanCommand('billing:status --fail-when-parked')->assertFailed()->run();
        $this->artisanCommand('billing:status --tenant=tenant-2 --fail-when-parked')->assertSuccessful()->run();
    }

    private function artisanCommand(string $command): PendingCommand
    {
        $pending = $this->artisan($command);
        self::assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }
}
