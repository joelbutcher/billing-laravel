<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Commands;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejectionReason;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\CustomerBalance\Command\ApplyBalanceToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Command\CreditBalance;
use JoelButcher\Billing\Core\CustomerBalance\Command\DebitBalance;
use JoelButcher\Billing\Core\CustomerBalance\Command\IngestGatewayApplication;
use JoelButcher\Billing\Core\CustomerBalance\Command\PushGatewayCredit;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReconcileMirror;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReverseApplication;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class CustomerBalanceHandlerTest extends CommandTestCase
{
    private CustomerBalanceId $balance;

    private OrderId $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->balance = CustomerBalanceId::fromString('balance-cus-1');
        $this->order = OrderId::fromString('ord-1');
    }

    public function test_internal_credit_is_credited_applied_reversed_and_debited(): void
    {
        $this->dispatch(
            $this->balance,
            new CreditBalance($this->balance, self::gbp('50.00'), CreditOrigin::of(CreditSource::Goodwill)),
            new ApplyBalanceToOrder($this->balance, $this->order, self::gbp('30.00')),
            new ReverseApplication($this->balance, $this->order, self::gbp('30.00')),
            new DebitBalance($this->balance, self::gbp('10.00')),
        );

        self::assertSame([
            'billing.balance.credited',
            'billing.balance.applied_to_order',
            'billing.balance.application_reversed',
            'billing.balance.debited',
        ], $this->recordedEvents());
    }

    public function test_gateway_held_credit_is_pushed_ingested_and_reconciled(): void
    {
        $this->dispatch(
            $this->balance,
            new PushGatewayCredit($this->balance, self::gbp('40.00'), CreditOrigin::of(CreditSource::Goodwill), self::ref('acme', 'customer', 'cus_1')),
            new IngestGatewayApplication($this->balance, self::gbp('40.00'), self::ref('acme', 'invoice', 'in_1'), 'evt-1'),
            new ReconcileMirror($this->balance, self::gbp('25.00')),
        );

        self::assertSame([
            'billing.balance.gateway_credit_pushed',
            'billing.balance.gateway_application_ingested',
            'billing.balance.mirror_discrepancy_detected',
        ], $this->recordedEvents());
    }

    public function test_a_rejected_balance_application_is_logged_not_thrown(): void
    {
        $logger = new RecordingLogger;
        $this->application()->instance(LoggerInterface::class, $logger);

        $this->dispatch($this->balance, new CreditBalance($this->balance, self::gbp('10.00'), CreditOrigin::of(CreditSource::Goodwill)));
        $before = DB::table('billing_events')->count();

        $this->dispatch($this->balance, new ApplyBalanceToOrder($this->balance, $this->order, self::gbp('30.00')));

        self::assertSame($before, DB::table('billing_events')->count());
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
        self::assertSame(BalanceRejectionReason::InsufficientBalance->value, $logger->records[0]['context']['reason']);
        self::assertSame('balance-cus-1', $logger->records[0]['context']['customer_balance_id']);
        self::assertSame('ord-1', $logger->records[0]['context']['order_id']);
    }
}
