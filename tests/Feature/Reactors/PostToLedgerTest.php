<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Reactors;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\LedgerRepository;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\Command\CreditBalance;
use JoelButcher\Billing\Core\Payments\Command\DisputePayment;
use JoelButcher\Billing\Core\Payments\Command\ResolveDispute;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Exceptions\LedgerPeriodClosed;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerEntry;
use Psl\Vec;
use Psr\Clock\ClockInterface;

final class PostToLedgerTest extends ReactorTestCase
{
    public function test_a_placed_order_posts_its_receivable_against_revenue(): void
    {
        $order = $this->draft('ord-1');
        $this->place($order);
        $this->settle();

        self::assertSame(['Dr accounts_receivable 100.00', 'Cr revenue 100.00'], $this->ledgerLines());
        self::assertSame(['event:billing.order.placed:ord-1'], BillingLedgerEntry::query()->pluck('source')->all());
        self::assertSame(['ledger-tenant-1'], BillingLedgerEntry::query()->distinct()->pluck('ledger_id')->all());
    }

    public function test_a_captured_payment_posts_a_balanced_charge(): void
    {
        $this->paidOrder();

        self::assertSame([
            'Dr accounts_receivable 100.00',
            'Cr revenue 100.00',
            'Dr gateway_clearing:acme 100.00',
            'Cr accounts_receivable 100.00',
        ], $this->ledgerLines());

        $charge = BillingLedgerEntry::query()->where('source', 'like', 'transaction:%')->sole();
        self::assertStringStartsWith('transaction:txn-', $charge->source);
    }

    public function test_a_lost_dispute_posts_a_chargeback_and_a_won_one_puts_the_money_back(): void
    {
        $payment = $this->paidOrder();
        $now = Instants::now($this->resolve(ClockInterface::class));

        $this->sendTo($payment, new DisputePayment(Money::of('60.00', 'GBP'), new ExternalRef(Provider::fromString('acme'), 'dispute', 'dp_1'), 'evt_dispute_1', $now));
        $this->settle();
        $this->sendTo($payment, new ResolveDispute(DisputeOutcome::Won, 'evt_resolved_1'));
        $this->settle();

        self::assertSame([
            'Dr chargebacks 60.00',
            'Cr gateway_clearing:acme 60.00',
            'Dr gateway_clearing:acme 60.00',
            'Cr chargebacks 60.00',
        ], Vec\slice($this->ledgerLines(), 4));
    }

    public function test_a_dispute_that_is_lost_moves_nothing_more(): void
    {
        $payment = $this->paidOrder();
        $now = Instants::now($this->resolve(ClockInterface::class));
        $this->sendTo($payment, new DisputePayment(Money::of('60.00', 'GBP'), new ExternalRef(Provider::fromString('acme'), 'dispute', 'dp_1'), 'evt_dispute_1', $now));
        $this->settle();
        $before = $this->ledgerLines();

        $this->sendTo($payment, new ResolveDispute(DisputeOutcome::Lost, 'evt_resolved_1'));
        $this->settle();

        self::assertSame($before, $this->ledgerLines());
    }

    public function test_a_goodwill_credit_posts_and_a_credit_note_credit_is_left_to_its_order(): void
    {
        $balance = CustomerBalanceId::fromString('balance-cus-1');

        $this->sendTo($balance, new CreditBalance($balance, Money::of('10.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill)));
        $this->sendTo($balance, new CreditBalance($balance, Money::of('5.00', 'GBP'), CreditOrigin::of(CreditSource::CreditNote)));
        $this->settle();

        self::assertSame(['Dr goodwill_credits 10.00', 'Cr customer_balance:internal 10.00'], $this->ledgerLines());
    }

    public function test_a_redelivered_capture_posts_once(): void
    {
        $this->paidOrder();
        $before = $this->ledgerLines();

        $this->redeliverEverything();
        $this->settle();

        self::assertSame($before, $this->ledgerLines());
        self::assertSame(1, BillingLedgerEntry::query()->where('source', 'like', 'transaction:%')->count());
    }

    public function test_a_posting_into_a_closed_period_fails_delivery_naming_its_source(): void
    {
        $ledgers = $this->resolve(LedgerRepository::class);

        $this->as('tenant-1', 'corr-ledger', static function () use ($ledgers): void {
            $ledger = $ledgers->retrieve(LedgerId::fromString('ledger-tenant-1'));
            $ledger->closePeriod(new AccountingPeriod('2999-12', Instant::of(32_503_680_000)));
            $ledgers->persist($ledger);
        });

        $order = $this->draft('ord-1');
        $this->place($order);

        $this->expectException(LedgerPeriodClosed::class);
        $this->expectExceptionMessage('billing.order.placed:ord-1');

        $this->relay();
    }
}
