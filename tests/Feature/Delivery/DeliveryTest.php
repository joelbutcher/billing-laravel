<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use Brick\Money\Currency;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\AddOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Laravel\BillingServiceProvider;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use Superscript\Monads\Option\None;

final class DeliveryTest extends DeliveryTestCase
{
    use MultiTenant;

    /** @var list<array{header: mixed, tenant: string, correlation: string, correlationHeader: mixed}> */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->application()->instance(ContextRecordingReactor::class, new ContextRecordingReactor(
            $this->resolve(TenantContext::class),
            $this->resolve(CorrelationContext::class),
            function (array $seen): void {
                $this->seen[] = $seen;
            },
        ));
        $this->application()->tag([ContextRecordingReactor::class], BillingServiceProvider::REACTORS_TAG);
    }

    public function test_a_worker_relaying_two_tenants_back_to_back_stamps_each_run_s_own_tenant(): void
    {
        $a = OrderId::fromString('ord-a');
        $b = OrderId::fromString('ord-b');

        foreach ([self::drafting($a), self::drafting($b), self::line(), self::line()] as $index => $command) {
            $index % 2 === 0
                ? $this->send($command, $a, 'tenant-1', 'corr-a')
                : $this->send($command, $b, 'tenant-2', 'corr-b');
        }

        $this->place($a, 'tenant-1', 'corr-a');
        $this->place($b, 'tenant-2', 'corr-b');

        self::assertSame(
            ['tenant-1', 'tenant-2', 'tenant-1', 'tenant-2', 'tenant-1', 'tenant-2'],
            DB::table('billing_message_outbox')->orderBy('id')->pluck('tenant_id')->all(),
        );

        // A long-lived worker still holding a tenant and a correlation from earlier work.
        $relayed = $this->resolve(TenantContext::class)->within(
            TenantId::fromString('tenant-stale'),
            fn (): int => $this->resolve(CorrelationContext::class)->within(CorrelationId::fromString('corr-stale'), fn (): int => $this->relay()),
        );
        // Six order events, and for each placement the reactors' allocation opening and the
        // ledger's two accounts and its entry.
        self::assertSame(14, $relayed);

        $this->drain();

        foreach ($this->seen as $seen) {
            self::assertSame($seen['header'], $seen['tenant'], 'A reactor ran as another run\'s tenant.');
            self::assertSame($seen['correlationHeader'], $seen['correlation']);
        }
        self::assertCount(14, $this->seen);

        $expected = [
            'ord-a' => ['tenant-1', 'corr-a'],
            'alloc-ord-a' => ['tenant-1', 'corr-a'],
            'ledger-tenant-1' => ['tenant-1', 'corr-a'],
            'ord-b' => ['tenant-2', 'corr-b'],
            'alloc-ord-b' => ['tenant-2', 'corr-b'],
            'ledger-tenant-2' => ['tenant-2', 'corr-b'],
        ];
        $events = $this->storedEvents();
        self::assertContains('billing.order.payment_deadline_set', array_column($events, 'event'));

        foreach ($events as $event) {
            self::assertSame($expected[$event['stream']], [$event['tenant'], $event['correlation']], "{$event['event']} on {$event['stream']} carries another run's context.");
        }

        foreach (DB::table('billing_processes')->get() as $process) {
            $row = (array) $process;
            self::assertSame($row['scope'] === 'ord-a' ? 'tenant-1' : 'tenant-2', $row['tenant_id']);
        }

        foreach (DB::table('billing_deadlines')->get() as $deadline) {
            $row = (array) $deadline;
            self::assertSame($row['process_scope'] === 'ord-a' ? 'tenant-1' : 'tenant-2', $row['tenant_id']);
        }
    }

    private static function drafting(OrderId $order): DraftOrder
    {
        return new DraftOrder($order, CustomerId::fromString('cus-'.$order->value), OrderOrigin::Checkout, Currency::of('GBP'));
    }

    private static function line(): AddOrderLine
    {
        return new AddOrderLine(new OrderLine(LineId::fromString('line-1'), new None, 'Annual plan', 1, Money::of('100.00', 'GBP'), [], [], Money::of('100.00', 'GBP')));
    }

    public function test_the_worker_s_own_context_is_restored_after_relaying(): void
    {
        $this->place($this->draft('ord-a', 'tenant-1', 'corr-a'), 'tenant-1', 'corr-a');

        $this->relay();

        $this->expectException(MissingTenantContext::class);

        $this->resolve(TenantContext::class)->current();
    }
}
