<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DateTimeImmutable;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\CompleteOrder;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Ordering\Command\MarkPaid;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Ordering\Event\OrderCompleted;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedRefunded;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Laravel\Ports\ClaimedDeadline;
use JoelButcher\Billing\Laravel\Process\ProcessRunner;
use JoelButcher\Billing\Laravel\Tests\Feature\Delivery\DeliveryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProcessRunnerTest extends DeliveryTestCase
{
    public function test_placing_an_order_starts_settlement_and_commands_a_payment_deadline(): void
    {
        $this->place($this->draft('ord-1'));

        self::assertGreaterThan(0, $this->relay());

        $process = DB::table('billing_processes')->where('process_type', 'order_settlement')->first();
        self::assertNotNull($process);
        self::assertSame('ord-1', ((array) $process)['scope']);
        self::assertSame(1, DB::table('billing_processes')->count(), 'A saga the message changed nothing for leaves no row.');
        self::assertContains(SetPaymentDeadline::class, $this->pendingEffectClasses());
    }

    public function test_a_completed_saga_ignores_a_late_deadline_firing(): void
    {
        $order = $this->draft('ord-1');
        $this->place($order);
        $this->relay();
        $this->drain();

        $deadline = DB::table('billing_deadlines')->value('deadline_id');
        self::assertIsString($deadline);

        $this->send(new MarkPaid(Money::of('100.00', 'GBP')), $order);
        $this->relay();
        $this->drain();

        $key = self::key();
        self::assertSame(0, DB::table('billing_processes')->where('process_key', $key->key())->value('is_complete') ? 1 : 0, 'A paid order\'s settlement stays open, following payments in case funding is reversed.');

        $this->send(new CompleteOrder, $order);
        $this->relay();
        $this->drain();

        self::assertSame(1, DB::table('billing_processes')->where('process_key', $key->key())->value('is_complete') ? 1 : 0, 'Completing the order completes its settlement.');
        $versionBefore = DB::table('billing_processes')->where('process_key', $key->key())->value('version');
        $effectsBefore = DB::table('billing_process_effects')->count();

        // The firing raced the cancellation: it is delivered although the order was paid and completed.
        $this->resolve(ProcessRunner::class)->fire(
            new ClaimedDeadline($key, new DeadlineFired(DeadlineId::fromString($deadline), Instant::of(1_900_000_000))),
            Instant::of(1_900_000_000),
        );

        self::assertSame($versionBefore, DB::table('billing_processes')->where('process_key', $key->key())->value('version'));
        self::assertSame($effectsBefore, DB::table('billing_process_effects')->count());
        self::assertNotContains(ExpireOrder::class, $this->pendingEffectClasses());
    }

    /**
     * @return iterable<string, array{object}>
     */
    public static function finalOrderEvents(): iterable
    {
        yield 'billing.order.completed' => [new OrderCompleted];
        yield 'billing.order.marked_refunded' => [new OrderMarkedRefunded(Money::of('100.00', 'GBP'))];
        yield 'billing.order.marked_partially_refunded' => [new OrderMarkedPartiallyRefunded(Money::of('40.00', 'GBP'))];
        yield 'billing.order.expired' => [new OrderExpired(Instant::of(1_900_000_000))];
        yield 'billing.order.cancelled' => [new OrderCancelled];
    }

    #[DataProvider('finalOrderEvents')]
    public function test_a_paid_order_s_settlement_follows_it_until_the_order_is_final(object $final): void
    {
        $order = $this->draft('ord-1');
        $this->place($order);
        $this->relay();
        $this->drain();
        $this->send(new MarkPaid(Money::of('100.00', 'GBP')), $order);
        $this->relay();
        $this->drain();

        $key = self::key();
        $state = DB::table('billing_processes')->where('process_key', $key->key())->value('state');
        self::assertIsString($state);
        $decoded = json_decode($state, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('paid', $decoded['phase'] ?? null);
        self::assertFalse((bool) DB::table('billing_processes')->where('process_key', $key->key())->value('is_complete'));

        $message = new Message($final, [
            Header::EVENT_ID => 'evt-final',
            Header::AGGREGATE_ROOT_ID => $order,
            Header::TIME_OF_RECORDING => new DateTimeImmutable('@1900000000')->format(Header::TIME_OF_RECORDING_FORMAT),
            MessageHeaders::TENANT_ID => 'tenant-1',
            MessageHeaders::CORRELATION_ID => 'corr-1',
        ]);
        $runner = $this->resolve(ProcessRunner::class);
        $this->as('tenant-1', 'corr-1', static fn () => $runner->handle($message));

        self::assertSame(1, DB::table('billing_processes')->where('process_key', $key->key())->where('is_complete', true)->count());
    }

    public function test_a_redelivered_message_decides_nothing_new(): void
    {
        $this->place($this->draft('ord-1'));
        $this->relay();
        $effects = DB::table('billing_process_effects')->count();

        DB::table('billing_message_outbox')->update(['consumed' => false]);
        $this->relay();

        self::assertSame($effects, DB::table('billing_process_effects')->count());
    }

    private static function key(): ProcessStateKey
    {
        return new ProcessStateKey(
            OrderSettlementProcess::type(),
            TenantId::fromString('tenant-1'),
            CorrelationId::fromString('corr-1'),
            'ord-1',
        );
    }
}
