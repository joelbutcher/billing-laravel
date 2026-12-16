<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd;

use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\CustomerBalance\Command\CreditBalance;
use JoelButcher\Billing\Core\Ordering\Command\CreditOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Command\PlaceOrder;
use JoelButcher\Billing\Core\Ordering\Command\RecordLineCredit;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Projections\Models\BillingCustomerBalance;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerLine;

/**
 * A paid order credited in part by a credit note: £50.00 of its plan and the £5.00 levy on it.
 */
final class CreditNotePathTest extends EndToEndTestCase
{
    public function test_a_credit_note_relieves_the_tax_and_the_credit_it_grants_is_posted_once(): void
    {
        $order = $this->placeOrder();
        $this->payByCard($order, '125.00');

        $this->credit($order);
        $this->settle();

        $this->assertRecorded('billing.order.line_credited');
        $this->assertRecorded('billing.order.netted_to_credit');
        self::assertSame(0, BillingCustomerBalance::query()->count());

        // Giving the customer the credit to spend is the application's decision.
        $balance = CustomerBalanceId::fromString('balance-cus-1');
        $bus = $this->resolve(CommandBus::class);
        $this->inBillingContext(static fn () => $bus->dispatch(AddressedCommand::of($balance, new CreditBalance($balance, Money::of('55.00', 'GBP'), CreditOrigin::of(CreditSource::CreditNote)))));
        $this->settle();

        self::assertSame(5_500, BillingCustomerBalance::query()->sole()->available);
        $balances = [];
        foreach (BillingLedgerLine::query()->get() as $line) {
            $balances[$line->account] = ($balances[$line->account] ?? 0) + ($line->side === 'credit' ? $line->amount : -$line->amount);
        }
        self::assertSame(500, $balances['tax_liability:LEVY'] ?? null);
        self::assertSame(-5_000, $balances['credit_notes'] ?? null);
        self::assertSame(5_500, $balances['customer_balance:internal'] ?? null);
        self::assertSame(0, array_sum($balances));
    }

    private function credit(OrderId $order): void
    {
        $plan = LineId::fromString('plan');
        $credit = OrderId::fromString('credit-1');
        $creditLine = LineId::fromString('credit-plan');
        $net = Money::of('50.00', 'GBP');
        $taxes = [new TaxTotal('LEVY', Money::of('5.00', 'GBP'))];
        $bus = $this->resolve(CommandBus::class);
        $orders = $this->resolve(OrderRepository::class);

        $this->inBillingContext(static function () use ($order, $plan, $credit, $creditLine, $net, $taxes, $bus, $orders): void {
            $position = $orders->retrieve($order)->creditPosition($plan);
            $bus->dispatch(AddressedCommand::of($order, new RecordLineCredit($plan, $net, $taxes, RelievingDocument::creditNote($credit, $creditLine))));
            $bus->dispatch(AddressedCommand::of($credit, new DraftOrder($credit, CustomerId::fromString('cus-1'), OrderOrigin::CreditNote, Currency::of('GBP'))));
            $bus->dispatch(AddressedCommand::of($credit, new CreditOrderLine($creditLine, $position, $net, $taxes, 'Half the annual plan')));
        });
        $this->inBillingContext(fn () => $bus->dispatch(AddressedCommand::of($credit, new PlaceOrder($this->now()))));
    }
}
