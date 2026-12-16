<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Projectors;

use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalState;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceApplicationReversed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedSettled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceDebited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementDisabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementEnabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalFailed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalPaid;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalRequested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalSubmitted;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\Models\BillingBalanceWithdrawal;
use JoelButcher\Billing\Laravel\Projections\Models\BillingCustomerBalance;
use JoelButcher\Billing\Laravel\Projections\Models\BillingShortfallSettlingBalance;
use JoelButcher\Billing\Laravel\Projections\Projector;
use JoelButcher\Billing\Laravel\Projections\Values;
use Psl\Str;

/**
 * Keeps `billing_customer_balances`, the internal credit each balance holds per currency, with
 * `billing_balance_withdrawals` and `billing_shortfall_settling_balances`.
 *
 * Every fact that moves credit moves the balance. Added: a credit, a reversed application, a failed
 * withdrawal, and what a won dispute restores. Taken: a debit, an application to an order, a requested
 * withdrawal, what a chargeback recovers, and what a later credit pays off a chargeback still owed. The
 * provider-side mirror of a gateway-held balance is not internal credit and is not counted.
 */
final readonly class CustomerBalanceProjector implements Projector
{
    private const string PREFIX = 'balance-';

    public function __construct(
        private TenantContext $tenants,
    ) {}

    public function name(): string
    {
        return 'customer_balances';
    }

    public function handles(): array
    {
        return [
            BalanceApplicationReversed::class,
            BalanceAppliedToOrder::class,
            BalanceChargebackOwedSettled::class,
            BalanceChargebackRecovered::class,
            BalanceChargebackRecoveryRestored::class,
            BalanceCredited::class,
            BalanceDebited::class,
            BalanceShortfallSettlementDisabled::class,
            BalanceShortfallSettlementEnabled::class,
            BalanceWithdrawalFailed::class,
            BalanceWithdrawalPaid::class,
            BalanceWithdrawalRequested::class,
            BalanceWithdrawalSubmitted::class,
        ];
    }

    public function project(Message $message): void
    {
        $balance = Messages::stream($message);
        $event = $message->payload();

        match (true) {
            $event instanceof BalanceCredited,
            $event instanceof BalanceApplicationReversed => $this->move($balance, $event->amount),
            $event instanceof BalanceChargebackRecoveryRestored => $this->move($balance, $event->restored),
            $event instanceof BalanceDebited,
            $event instanceof BalanceAppliedToOrder,
            $event instanceof BalanceChargebackOwedSettled => $this->move($balance, $event->amount->negated()),
            $event instanceof BalanceChargebackRecovered => $this->move($balance, $event->recovered->negated()),
            $event instanceof BalanceWithdrawalRequested => $this->requestWithdrawal($balance, $event),
            $event instanceof BalanceWithdrawalSubmitted => $this->moveWithdrawal($balance, $event->withdrawal, WithdrawalState::SubmittedToGateway),
            $event instanceof BalanceWithdrawalPaid => $this->moveWithdrawal($balance, $event->withdrawal, WithdrawalState::Paid),
            $event instanceof BalanceWithdrawalFailed => $this->failWithdrawal($balance, $event),
            $event instanceof BalanceShortfallSettlementEnabled => BillingShortfallSettlingBalance::query()->insertOrIgnore([
                'balance_id' => $balance,
                'tenant_id' => $this->tenants->current()->toString(),
            ]),
            $event instanceof BalanceShortfallSettlementDisabled => BillingShortfallSettlingBalance::query()->where('balance_id', $balance)->delete(),
            default => null,
        };
    }

    private function requestWithdrawal(string $balance, BalanceWithdrawalRequested $event): void
    {
        BillingBalanceWithdrawal::query()->insert([
            'withdrawal_id' => $event->withdrawal->value,
            'balance_id' => $balance,
            'currency' => $event->amount->getCurrency()->getCurrencyCode(),
            'amount' => Values::minor($event->amount),
            'state' => WithdrawalState::Requested->value,
            'tenant_id' => $this->tenants->current()->toString(),
        ]);
        $this->move($balance, $event->amount->negated());
    }

    /**
     * The failure does not say how much comes back: the request did.
     */
    private function failWithdrawal(string $balance, BalanceWithdrawalFailed $event): void
    {
        $this->moveWithdrawal($balance, $event->withdrawal, WithdrawalState::Failed, ['failure_reason' => $event->error->message]);

        $withdrawal = BillingBalanceWithdrawal::query()
            ->where('balance_id', $balance)
            ->where('withdrawal_id', $event->withdrawal->value)
            ->firstOrFail();

        $this->move($balance, $withdrawal->amountMoney());
    }

    /**
     * @param  array<string, string>  $columns
     */
    private function moveWithdrawal(string $balance, WithdrawalId $withdrawal, WithdrawalState $state, array $columns = []): void
    {
        BillingBalanceWithdrawal::query()
            ->where('balance_id', $balance)
            ->where('withdrawal_id', $withdrawal->value)
            ->update(['state' => $state->value, ...$columns]);
    }

    private function move(string $balance, Money $amount): void
    {
        $currency = $amount->getCurrency()->getCurrencyCode();

        BillingCustomerBalance::query()->insertOrIgnore([
            'balance_id' => $balance,
            'customer_id' => Str\starts_with($balance, self::PREFIX) ? Str\strip_prefix($balance, self::PREFIX) : null,
            'currency' => $currency,
            'available' => 0,
            'tenant_id' => $this->tenants->current()->toString(),
        ]);
        BillingCustomerBalance::query()
            ->where('balance_id', $balance)
            ->where('currency', $currency)
            ->increment('available', Values::minor($amount));
    }
}
