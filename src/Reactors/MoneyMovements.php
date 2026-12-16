<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceRepository;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceRepository;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceDebit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackReversal;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRepository;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\ChargebackRecoveryTransactionFactory;
use JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceApplicationReversed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedSettled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalPaid;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNetRecorded;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeFeeCharged;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\PaymentTransactionFactory;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementFeeRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementPayoutRecorded;
use JoelButcher\Billing\Laravel\Exceptions\UnpostableMessage;
use JoelButcher\Billing\Laravel\Projections\AvailableBalances;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrderLine;
use JoelButcher\Billing\Laravel\Projections\Models\BillingRefund;
use Psl\Vec;

/**
 * Builds the ledger transactions a message stands for, with the core's factories. PostToLedger lists
 * which facts these are, and posts them.
 *
 * @internal
 */
final readonly class MoneyMovements
{
    public const array FACTS = [
        OrderNettedToCredit::class,
        PaymentCaptured::class,
        PaymentConfirmed::class,
        PaymentDisputed::class,
        PaymentDisputeResolved::class,
        PaymentDisputeFeeCharged::class,
        RefundSucceeded::class,
        RefundReversed::class,
        LenderAdvanceFunded::class,
        LenderAdvanceCommissionRecorded::class,
        LenderAdvanceCommissionClawbackRecorded::class,
        LenderAdvanceClawbackRecorded::class,
        LenderAdvanceRefundedToLender::class,
        LenderAdvanceEndedEarly::class,
        LenderStatementNetRecorded::class,
        SettlementFeeRecorded::class,
        SettlementPayoutRecorded::class,
        BalanceCredited::class,
        BalanceAppliedToOrder::class,
        BalanceApplicationReversed::class,
        BalanceWithdrawalPaid::class,
        BalanceChargebackRecovered::class,
        BalanceChargebackRecoveryRestored::class,
        BalanceChargebackOwedSettled::class,
        BalanceChargebackOwedWrittenOff::class,
    ];

    public function __construct(
        private MessageRepository $messages,
        private RefundRepository $refunds,
        private LenderAdvanceRepository $advances,
        private CustomerBalanceRepository $balances,
    ) {}

    /**
     * @return list<MoneyMovement>
     *
     * @throws UnpostableMessage when a stream did not produce the transaction its event names
     */
    public function of(Message $message): array
    {
        $event = $message->payload();
        $stream = Messages::stream($message);
        $id = PostToLedger::transactionIdOf($message);

        return match (true) {
            $event instanceof PaymentCaptured => self::only(PaymentTransactionFactory::fromCaptured($event, $id, PaymentId::fromString($stream))),
            $event instanceof PaymentConfirmed => self::only(PaymentTransactionFactory::fromConfirmed($event, $id, PaymentId::fromString($stream))),
            $event instanceof PaymentDisputed => self::only(PaymentTransactionFactory::fromDisputed($event, $id, PaymentId::fromString($stream))),
            $event instanceof PaymentDisputeFeeCharged => self::only(PaymentTransactionFactory::fromDisputeFeeCharged($event, $id, PaymentId::fromString($stream))),
            $event instanceof PaymentDisputeResolved => $this->wonDispute($event, $stream, $id, $message),
            $event instanceof RefundSucceeded => [new MoneyMovement($this->refundTransaction($stream, $event->transactionId), self::refundedOrders($stream))],
            $event instanceof RefundReversed => $this->reversedRefund($event, $stream),
            $event instanceof LenderAdvanceFunded,
            $event instanceof LenderAdvanceCommissionRecorded,
            $event instanceof LenderAdvanceCommissionClawbackRecorded,
            $event instanceof LenderAdvanceClawbackRecorded => $this->advanceTransactions($stream, [], $event->transactionId),
            $event instanceof LenderAdvanceRefundedToLender => $this->advanceTransactions($stream, Vec\values($event->orderIds), $event->transactionId),
            $event instanceof LenderAdvanceEndedEarly => $this->advanceTransactions(
                $stream,
                Vec\values($event->orderIds),
                ...$event->undone->isPositive() ? [$event->refundTransactionId] : [],
                ...$event->taken->isGreaterThan($event->undone) ? [$event->clawbackTransactionId] : [],
            ),
            $event instanceof LenderStatementNetRecorded,
            $event instanceof SettlementFeeRecorded,
            $event instanceof SettlementPayoutRecorded => self::only($event->transaction),
            $event instanceof OrderNettedToCredit => $this->nettedCredit($event, $stream, $id, $message),
            default => $this->balanceMovements($message),
        };
    }

    /**
     * @return list<MoneyMovement>
     */
    private static function only(Transaction ...$transactions): array
    {
        return Vec\map(Vec\values($transactions), static fn (Transaction $transaction): MoneyMovement => new MoneyMovement($transaction));
    }

    /**
     * A dispute won gives the disputed money back, under the dispute's own reference. A lost one moves
     * nothing more: the money left when the dispute opened.
     *
     * @return list<MoneyMovement>
     *
     * @throws UnpostableMessage
     */
    private function wonDispute(PaymentDisputeResolved $resolved, string $payment, TransactionId $id, Message $message): array
    {
        if ($resolved->outcome !== DisputeOutcome::Won) {
            return [];
        }

        // The resolution closes the dispute opened last before it.
        $disputed = null;

        foreach ($this->messages->retrieveAll(PaymentId::fromString($payment)) as $earlier) {
            if ($earlier->aggregateVersion() >= $message->aggregateVersion()) {
                break;
            }

            $fact = $earlier->payload();
            $disputed = $fact instanceof PaymentDisputed ? $fact : $disputed;
        }

        if ($disputed === null) {
            throw UnpostableMessage::withoutTransaction('billing.payment.dispute_resolved', $payment, $id->toString());
        }

        return self::only(new Transaction(
            $id,
            new ChargebackReversal,
            $disputed->amount,
            $disputed->reference,
            new Provenance(ProvenanceType::Payment, $payment),
            Messages::recordedAt($message),
        ));
    }

    /**
     * @throws UnpostableMessage
     */
    private function refundTransaction(string $refund, TransactionId $id): Transaction
    {
        return $this->refunds->retrieve(RefundId::fromString($refund))->producedTransaction()
            ->unwrapOrElse(static fn () => throw UnpostableMessage::withoutTransaction('refund', $refund, $id->toString()));
    }

    /**
     * @return list<MoneyMovement>
     *
     * @throws UnpostableMessage
     */
    private function reversedRefund(RefundReversed $reversed, string $refund): array
    {
        $reversal = $this->refunds->retrieve(RefundId::fromString($refund))->reversalTransaction()
            ->unwrapOrElse(static fn () => throw UnpostableMessage::withoutTransaction('billing.refund.reversed', $refund, $reversed->transactionId->toString()));

        return [new MoneyMovement($reversal, self::refundedOrders($refund), $this->refundTransaction($refund, $reversed->transactionId))];
    }

    /**
     * The order whose payment was refunded. None for a refunded top-up, which sold nothing.
     *
     * @return list<OrderId>
     */
    private static function refundedOrders(string $refund): array
    {
        $order = BillingRefund::query()->find($refund)?->order_id;

        return $order === null || $order === '' ? [] : [OrderId::fromString($order)];
    }

    /**
     * The advance's transactions with the given ids. Only a refund to the lender undoes the sale, so
     * only that one gives anything back.
     *
     * @param  list<OrderId>  $orders
     * @return list<MoneyMovement>
     *
     * @throws UnpostableMessage
     */
    private function advanceTransactions(string $advance, array $orders, TransactionId ...$ids): array
    {
        $produced = [];

        foreach ($this->advances->retrieve(LenderAdvanceId::fromString($advance))->producedTransactions() as $transaction) {
            $produced[$transaction->id->toString()] = $transaction;
        }

        return Vec\map(Vec\values($ids), static function (TransactionId $id) use ($produced, $orders, $advance): MoneyMovement {
            $transaction = $produced[$id->toString()] ?? throw UnpostableMessage::withoutTransaction('lender advance', $advance, $id->toString());

            return new MoneyMovement($transaction, PostToLedger::reversesSupply($transaction) ? $orders : []);
        });
    }

    /**
     * The credit a corrective document owes back, booked to the customer's balance with the tax it
     * relieves. The balance is `balance-{customerId}`, the convention AvailableBalances reads.
     *
     * @return list<MoneyMovement>
     *
     * @throws UnpostableMessage when the order has not been projected
     */
    private function nettedCredit(OrderNettedToCredit $netted, string $order, TransactionId $id, Message $message): array
    {
        $customer = BillingOrder::query()->find($order)?->customer_id;

        if ($customer === null || $order === '') {
            throw UnpostableMessage::withoutTransaction('billing.order.netted_to_credit', $order, $id->toString());
        }

        $originals = [];

        foreach (BillingOrderLine::query()->where('order_id', $order)->orderBy('id')->get() as $line) {
            if ($line->credits_order_id !== null) {
                $originals[$line->credits_order_id] = OrderId::fromString($line->credits_order_id);
            }
        }

        return [new MoneyMovement(
            CreditNoteTransactionFactory::forNettedCredit(
                $netted,
                CustomerBalanceId::fromString(AvailableBalances::balanceOf($customer)),
                self::internal('credit_note', $order),
                $id,
                Messages::recordedAt($message),
            ),
            Vec\values($originals),
        )];
    }

    /**
     * @return list<MoneyMovement>
     *
     * @throws UnpostableMessage
     */
    private function balanceMovements(Message $message): array
    {
        $event = $message->payload();
        $stream = Messages::stream($message);
        $balance = CustomerBalanceId::fromString($stream);
        $id = PostToLedger::transactionIdOf($message);
        $at = Messages::recordedAt($message);

        return match (true) {
            $event instanceof BalanceCredited => $this->balanceCredit($event, $stream, $message),
            $event instanceof BalanceAppliedToOrder => self::only(self::onBalance($message, new BalanceDebit, $event->amount, 'balance_application', $event->orderId->toString())),
            $event instanceof BalanceApplicationReversed => self::only(self::onBalance($message, new BalanceCredit, $event->amount, 'balance_application_reversal', $event->orderId->toString())),
            $event instanceof BalanceWithdrawalPaid => self::only(
                $this->balances->retrieve($balance)->producedWithdrawalTransaction($event->withdrawal)
                    ->unwrapOrElse(static fn () => throw UnpostableMessage::withoutTransaction('billing.balance.withdrawal_paid', $stream, $event->transaction->toString())),
            ),
            $event instanceof BalanceChargebackRecovered => self::only(...ChargebackRecoveryTransactionFactory::forRecovery(
                $event,
                $balance,
                self::internal('dispute', $event->dispute),
                $id,
                PostToLedger::transactionIdOf($message, 'applied'),
                $at,
            )),
            $event instanceof BalanceChargebackRecoveryRestored => self::only(
                ...ChargebackRecoveryTransactionFactory::forRestoration(
                    $event,
                    $balance,
                    self::internal('dispute', $event->dispute),
                    $id,
                    PostToLedger::transactionIdOf($message, 'credited'),
                    $at,
                ),
                ...ChargebackRecoveryTransactionFactory::forRestoredWriteOff(
                    $event,
                    $balance,
                    self::internal('dispute', $event->dispute),
                    PostToLedger::transactionIdOf($message, 'written-off'),
                    $at,
                )->mapOr([], static fn (Transaction $restored): array => [$restored]),
            ),
            $event instanceof BalanceChargebackOwedSettled => self::only(
                ChargebackRecoveryTransactionFactory::forOwedSettlement($event, $balance, self::internal('dispute', $event->dispute), $id, $at),
            ),
            $event instanceof BalanceChargebackOwedWrittenOff => self::only(
                ChargebackRecoveryTransactionFactory::forOwedWriteOff($event, $balance, self::internal('write_off', $event->reference), $id, $at),
            ),
            default => [],
        };
    }

    /**
     * A credit to the balance, typed by who paid for it. Refund and credit-note credits are left to
     * the refund and the netted order that already book them.
     *
     * @return list<MoneyMovement>
     */
    private function balanceCredit(BalanceCredited $credited, string $balance, Message $message): array
    {
        $source = $credited->origin->source;

        return $source === CreditSource::RefundToBalance || $source === CreditSource::CreditNote
            ? []
            : self::only(self::onBalance($message, $source->toLedgerTransactionType(), $credited->amount, 'balance_credit', PostToLedger::transactionIdOf($message)->toString()));
    }

    /**
     * @param  non-empty-string  $type
     * @param  non-empty-string  $reference
     */
    private static function onBalance(Message $message, TransactionType $as, Money $amount, string $type, string $reference): Transaction
    {
        return new Transaction(
            PostToLedger::transactionIdOf($message),
            $as,
            $amount,
            self::internal($type, $reference),
            new Provenance(ProvenanceType::CustomerBalance, Messages::stream($message)),
            Messages::recordedAt($message),
        );
    }

    /**
     * @param  non-empty-string  $type
     * @param  non-empty-string  $id
     */
    private static function internal(string $type, string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('internal'), $type, $id);
    }
}
