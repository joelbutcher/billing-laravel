<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd;

use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootId;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalState;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\CustomerBalance\Command\CreditBalance;
use JoelButcher\Billing\Core\CustomerBalance\Command\FailBalanceWithdrawal;
use JoelButcher\Billing\Core\CustomerBalance\Command\MarkBalanceWithdrawalPaid;
use JoelButcher\Billing\Core\CustomerBalance\Command\RequestBalanceWithdrawal;
use JoelButcher\Billing\Core\CustomerBalance\Command\SettleShortfallsFromCredit;
use JoelButcher\Billing\Core\CustomerBalance\Command\StopSettlingShortfallsFromCredit;
use JoelButcher\Billing\Core\CustomerBalance\Command\SubmitBalanceWithdrawal;
use JoelButcher\Billing\Core\Payments\Command\CapturePayment;
use JoelButcher\Billing\Core\Payments\Command\DisputePayment;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Payments\Command\ResolveDispute;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Projections\Models\BillingBalanceWithdrawal;
use JoelButcher\Billing\Laravel\Projections\Models\BillingCustomerBalance;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerEntry;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Projections\Models\BillingShortfallSettlingBalance;
use JoelButcher\Billing\Laravel\Reactors\CreditTopUps;
use JoelButcher\Billing\Laravel\Reactors\TopUpBalanceResolver;
use JoelButcher\Billing\Laravel\Tests\Feature\Commands\RecordingLogger;
use Psr\Log\LoggerInterface;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Option\Some;

/**
 * Money a customer holds with you: topped up by card, spent on orders, charged back and withdrawn.
 */
final class CustomerBalancePathTest extends EndToEndTestCase
{
    public function test_a_top_up_credits_the_balance_the_resolver_names_and_pays_the_next_order(): void
    {
        $this->topUpsGoToTheCustomer();

        $this->topUp('pay-top-up', '200.00');
        self::assertSame(20_000, $this->available());

        $order = $this->placeOrder();

        self::assertSame(OrderState::Paid->value, BillingOrder::query()->findOrFail($order->toString())->status);
        self::assertSame(7_500, $this->available());
        self::assertSame([], $this->card->gateway()->charges());
        $this->assertNoOpenSagas();
    }

    public function test_a_redelivered_top_up_credits_once(): void
    {
        $this->topUpsGoToTheCustomer();
        $this->topUp('pay-top-up', '200.00');

        DB::table('billing_message_outbox')->update(['consumed' => false]);
        $this->settle();

        self::assertSame(20_000, $this->available());
    }

    public function test_a_payment_with_no_order_and_no_balance_is_logged(): void
    {
        $logger = new RecordingLogger;
        $this->application()->instance(LoggerInterface::class, $logger);

        $this->topUp('pay-unknown', '50.00');

        $this->assertNotRecorded('billing.balance.credited');
        self::assertContains(CreditTopUps::UNCREDITED, array_column($logger->records, 'message'));
    }

    public function test_a_charged_back_top_up_is_recovered_and_a_won_dispute_restores_it(): void
    {
        $this->topUpsGoToTheCustomer();
        $payment = $this->topUp('pay-top-up', '200.00');
        $this->placeOrder();

        $workflow = CorrelationId::fromString('corr-pay-top-up');
        $this->to($payment, new DisputePayment(Money::of('200.00', 'GBP'), $this->ref('dispute', 'dp_1'), 'evt_dispute_1', $this->now()), $workflow);

        $this->assertRecorded('billing.balance.chargeback_recovered');
        self::assertSame(0, $this->available());

        $this->to($payment, new ResolveDispute(DisputeOutcome::Won, 'evt_resolved_1'), $workflow);

        $this->assertRecorded('billing.balance.chargeback_recovery_restored');
        self::assertSame(7_500, $this->available());
        $this->assertLedgerBalances();
    }

    public function test_a_withdrawal_leaves_the_balance_at_once_and_is_posted_when_paid(): void
    {
        $this->topUpsGoToTheCustomer();
        $this->topUp('pay-top-up', '200.00');
        $balance = $this->balance();
        $id = WithdrawalId::fromString('withdrawal-1');

        $this->to($balance, $this->withdraw($id, '80.00'));
        self::assertSame(12_000, $this->available());
        self::assertSame(WithdrawalState::Requested->value, $this->withdrawal()->state);

        $this->to($balance, new SubmitBalanceWithdrawal($balance, $id, new GatewayAck($this->ref('refund', 're_1'), $this->now())));
        self::assertSame(WithdrawalState::SubmittedToGateway->value, $this->withdrawal()->state);
        $before = BillingLedgerEntry::query()->count();

        $this->to($balance, new MarkBalanceWithdrawalPaid($balance, $id, $this->now()));

        self::assertSame(WithdrawalState::Paid->value, $this->withdrawal()->state);
        self::assertTrue($this->withdrawal()->amountMoney()->isEqualTo(Money::of('80.00', 'GBP')));
        self::assertSame(12_000, $this->available());
        self::assertSame($before + 1, BillingLedgerEntry::query()->count());
        $this->assertLedgerBalances();
    }

    public function test_a_failed_withdrawal_goes_back_to_the_balance(): void
    {
        $this->topUpsGoToTheCustomer();
        $this->topUp('pay-top-up', '200.00');
        $balance = $this->balance();
        $id = WithdrawalId::fromString('withdrawal-1');
        $this->to($balance, $this->withdraw($id, '80.00'));

        $this->to($balance, new FailBalanceWithdrawal($balance, $id, new GatewayError($this->card->provider(), 'account_closed', 'The account is closed.', false, new None), $this->now()));

        self::assertSame(20_000, $this->available());
        self::assertSame(WithdrawalState::Failed->value, $this->withdrawal()->state);
        self::assertSame('The account is closed.', $this->withdrawal()->failure_reason);
    }

    public function test_a_balance_that_settles_shortfalls_pays_an_earlier_order_from_later_credit(): void
    {
        $balance = $this->balance();
        $this->to($balance, new SettleShortfallsFromCredit($balance));
        self::assertTrue(BillingShortfallSettlingBalance::query()->whereKey($balance->toString())->exists());
        $this->to($balance, $this->goodwill('25.00'));

        $order = $this->placeOrder();
        $this->assertRecorded('billing.balance.shortfall_recorded');
        self::assertNotSame(OrderState::Paid->value, BillingOrder::query()->findOrFail($order->toString())->status);

        $this->to($balance, $this->goodwill('110.00'));

        self::assertSame(OrderState::Paid->value, BillingOrder::query()->findOrFail($order->toString())->status);
        self::assertSame(1_000, $this->available());
        $this->assertNoOpenSagas();
        $this->assertLedgerBalances();

        $this->to($balance, new StopSettlingShortfallsFromCredit($balance));
        self::assertFalse(BillingShortfallSettlingBalance::query()->whereKey($balance->toString())->exists());
    }

    private function topUpsGoToTheCustomer(): void
    {
        $this->application()->instance(TopUpBalanceResolver::class, new class implements TopUpBalanceResolver
        {
            public function balanceFor(PaymentId $payment): Option
            {
                return new Some(CustomerBalanceId::fromString('balance-cus-1'));
            }
        });
    }

    private function topUp(string $payment, string $amount): PaymentId
    {
        $id = PaymentId::fromString($payment);
        $workflow = CorrelationId::fromString('corr-'.$payment);
        $money = Money::of($amount, 'GBP');

        $this->to($id, new InitiatePayment($id, MethodFamily::Instant, $money, $this->card->provider(), new None, new None), $workflow);
        $this->to($id, new CapturePayment($money, $this->ref('charge', 'ch_'.$payment), 'evt_'.$payment, $this->now()), $workflow);

        return $id;
    }

    private function to(AggregateRootId $target, object $command, ?CorrelationId $workflow = null): void
    {
        $bus = $this->resolve(CommandBus::class);

        $this->inBillingContext(static fn () => $bus->dispatch(AddressedCommand::of($target, $command)), $workflow);
        $this->settle();
    }

    private function withdraw(WithdrawalId $id, string $amount): RequestBalanceWithdrawal
    {
        return new RequestBalanceWithdrawal(
            $this->balance(),
            $id,
            Money::of($amount, 'GBP'),
            $this->ref('charge', 'ch_pay-top-up'),
            new ChargeRefundability(Money::of('200.00', 'GBP'), Money::zero('GBP')),
        );
    }

    private function goodwill(string $amount): CreditBalance
    {
        return new CreditBalance($this->balance(), Money::of($amount, 'GBP'), CreditOrigin::of(CreditSource::Goodwill));
    }

    private function balance(): CustomerBalanceId
    {
        return CustomerBalanceId::fromString('balance-cus-1');
    }

    /**
     * @param  non-empty-string  $type
     * @param  non-empty-string  $id
     */
    private function ref(string $type, string $id): ExternalRef
    {
        return new ExternalRef($this->card->provider(), $type, $id);
    }

    private function available(): int
    {
        return BillingCustomerBalance::query()->where('balance_id', 'balance-cus-1')->sole()->available;
    }

    private function withdrawal(): BillingBalanceWithdrawal
    {
        return BillingBalanceWithdrawal::query()->findOrFail('withdrawal-1');
    }

    /**
     * What the ledger says customers are owed is what the read model says they hold.
     */
    private function assertLedgerBalances(): void
    {
        $lines = DB::table('billing_ledger_lines')->where('account', 'customer_balance:internal');

        self::assertSame(
            $this->available(),
            (int) (clone $lines)->where('side', 'credit')->sum('amount') - (int) (clone $lines)->where('side', 'debit')->sum('amount'),
        );
    }
}
