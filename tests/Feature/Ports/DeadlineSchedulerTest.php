<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Ports;

use Brick\DateTime\Instant;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ports\DeadlineScheduler;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Laravel\Exceptions\UndeliverableDeadline;
use JoelButcher\Billing\Laravel\Ports\ClaimedDeadline;
use JoelButcher\Billing\Laravel\Ports\DatabaseDeadlineScheduler;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class DeadlineSchedulerTest extends TestCase
{
    private DatabaseDeadlineScheduler $scheduler;

    private ProcessStateKey $process;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scheduler = $this->resolve(DatabaseDeadlineScheduler::class);
        $this->process = new ProcessStateKey(
            OrderSettlementProcess::type(),
            TenantId::fromString('tenant-1'),
            CorrelationId::fromString('corr-1'),
            'ord-1',
        );
    }

    public function test_the_port_is_bound_to_the_database_scheduler(): void
    {
        self::assertSame($this->scheduler, $this->resolve(DeadlineScheduler::class));
    }

    public function test_a_deadline_is_stored_with_the_process_it_returns_to(): void
    {
        $this->schedule('deadline-1', self::at(100));

        $row = (array) DB::table('billing_deadlines')->where('deadline_id', 'deadline-1')->first();

        self::assertSame('order_settlement', $row['process_type']);
        self::assertSame('tenant-1', $row['tenant_id']);
        self::assertSame('corr-1', $row['correlation_id']);
        self::assertSame('ord-1', $row['process_scope']);
        self::assertNull($row['fired_at']);
        self::assertNull($row['cancelled_at']);
    }

    public function test_rescheduling_replaces_and_cancelling_an_unknown_id_does_nothing(): void
    {
        $this->schedule('deadline-1', self::at(100));
        $this->schedule('deadline-1', self::at(500));

        $this->scheduler->cancel(DeadlineId::fromString('deadline-unknown'));

        self::assertSame(1, DB::table('billing_deadlines')->count());
        self::assertSame([], $this->scheduler->claimDue(self::at(400), 10), 'The replaced instant must no longer be due.');

        $claims = $this->scheduler->claimDue(self::at(500), 10);

        self::assertCount(1, $claims);
        self::assertEquals(new DeadlineFired(DeadlineId::fromString('deadline-1'), self::at(500)), $claims[0]->firing);
    }

    public function test_a_cancelled_deadline_is_never_claimed(): void
    {
        $this->schedule('deadline-1', self::at(100));
        $this->scheduler->cancel(DeadlineId::fromString('deadline-1'));

        self::assertSame([], $this->scheduler->claimDue(self::at(1_000), 10));
        self::assertNotNull(DB::table('billing_deadlines')->where('deadline_id', 'deadline-1')->value('cancelled_at'));
    }

    public function test_cancelling_a_fired_deadline_does_nothing(): void
    {
        $this->schedule('deadline-1', self::at(100));
        $this->scheduler->claimDue(self::at(100), 10);

        $this->scheduler->cancel(DeadlineId::fromString('deadline-1'));

        self::assertNull(DB::table('billing_deadlines')->where('deadline_id', 'deadline-1')->value('cancelled_at'));
    }

    public function test_a_due_deadline_is_claimed_once(): void
    {
        $this->schedule('deadline-1', self::at(100));

        $first = $this->scheduler->claimDue(self::at(200), 10);
        $second = $this->scheduler->claimDue(self::at(200), 10);

        self::assertCount(1, $first);
        self::assertSame([], $second);
        self::assertInstanceOf(ClaimedDeadline::class, $first[0]);
        self::assertTrue($first[0]->process->equals($this->process));
    }

    public function test_only_due_deadlines_are_claimed_earliest_first_up_to_the_limit(): void
    {
        $this->schedule('deadline-late', self::at(300));
        $this->schedule('deadline-early', self::at(100));
        $this->schedule('deadline-middle', self::at(200));
        $this->schedule('deadline-future', self::at(9_000));

        $claims = $this->scheduler->claimDue(self::at(1_000), 2);

        self::assertSame(['deadline-early', 'deadline-middle'], array_map(
            static fn (ClaimedDeadline $claim): string => $claim->firing->deadline->value,
            $claims,
        ));
    }

    public function test_a_delivery_that_fails_does_not_hold_back_the_deadlines_behind_it(): void
    {
        $this->schedule('deadline-early', self::at(100));
        $this->schedule('deadline-late', self::at(200));
        $delivered = [];

        try {
            $this->scheduler->fireDue(self::at(1_000), 10, static function (ClaimedDeadline $claim) use (&$delivered): void {
                if ($claim->firing->deadline->value === 'deadline-early') {
                    throw UndeliverableDeadline::outsideAnyProcess('deadline-early');
                }

                $delivered[] = $claim->firing->deadline->value;
            });
            self::fail('A failed delivery was swallowed.');
        } catch (UndeliverableDeadline $e) {
            self::assertStringContainsString('deadline-early', $e->getMessage());
        }

        self::assertSame(['deadline-late'], $delivered);
        self::assertNull(DB::table('billing_deadlines')->where('deadline_id', 'deadline-early')->value('fired_at'), 'The failed claim must be released for the next run.');
        self::assertNotNull(DB::table('billing_deadlines')->where('deadline_id', 'deadline-late')->value('fired_at'));
    }

    public function test_firing_one_tenants_deadlines_leaves_the_others_due(): void
    {
        $other = new ProcessStateKey(
            OrderSettlementProcess::type(),
            TenantId::fromString('tenant-2'),
            CorrelationId::fromString('corr-2'),
            'ord-2',
        );
        $this->schedule('deadline-1', self::at(100));
        $this->schedule('deadline-2', self::at(50), $other);
        $delivered = [];

        $fired = $this->scheduler->fireDueFor(TenantId::fromString('tenant-1'), self::at(1_000), 10, static function (ClaimedDeadline $claim) use (&$delivered): void {
            $delivered[] = $claim->firing->deadline->value;
        });

        self::assertSame(1, $fired);
        self::assertSame(['deadline-1'], $delivered);
        self::assertNull(DB::table('billing_deadlines')->where('deadline_id', 'deadline-2')->value('fired_at'), 'The other tenant\'s deadline must still be due.');

        $rest = $this->scheduler->claimDue(self::at(1_000), 10);

        self::assertCount(1, $rest);
        self::assertSame('deadline-2', $rest[0]->firing->deadline->value);
    }

    public function test_firing_one_tenants_deadlines_fires_only_those_due_up_to_the_limit(): void
    {
        $this->schedule('deadline-early', self::at(100));
        $this->schedule('deadline-late', self::at(200));
        $this->schedule('deadline-future', self::at(9_000));
        $delivered = [];

        $fired = $this->scheduler->fireDueFor(TenantId::fromString('tenant-1'), self::at(1_000), 1, static function (ClaimedDeadline $claim) use (&$delivered): void {
            $delivered[] = $claim->firing->deadline->value;
        });

        self::assertSame(1, $fired);
        self::assertSame(['deadline-early'], $delivered);
        self::assertSame(1, DB::table('billing_deadlines')->whereNotNull('fired_at')->count());
    }

    public function test_a_firing_keeps_its_instant_to_the_nanosecond(): void
    {
        $at = Instant::of(1_800_000_100, 123_456_789);
        $this->schedule('deadline-1', $at);

        $claims = $this->scheduler->claimDue(self::at(200), 10);

        self::assertTrue($claims[0]->firing->firedAt->isEqualTo($at));
    }

    public function test_a_deadline_outside_any_process_is_refused(): void
    {
        $this->expectException(UndeliverableDeadline::class);

        $this->scheduler->schedule(DeadlineId::fromString('deadline-1'), self::at(100), new DeadlineFired(DeadlineId::fromString('deadline-1'), self::at(100)));
    }

    public function test_a_command_that_is_not_a_firing_is_refused(): void
    {
        $this->expectException(UndeliverableDeadline::class);
        $this->expectExceptionMessage(ExpireOrder::class);

        $this->scheduler->forProcess($this->process, fn () => $this->scheduler->schedule(
            DeadlineId::fromString('deadline-1'),
            self::at(100),
            new ExpireOrder(self::at(100)),
        ));
    }

    private function schedule(string $id, Instant $at, ?ProcessStateKey $process = null): void
    {
        $deadline = DeadlineId::fromString($id);

        $this->scheduler->forProcess($process ?? $this->process, fn () => $this->scheduler->schedule($deadline, $at, new DeadlineFired($deadline, $at)));
    }

    private static function at(int $second): Instant
    {
        return Instant::of(1_800_000_000 + $second);
    }
}
