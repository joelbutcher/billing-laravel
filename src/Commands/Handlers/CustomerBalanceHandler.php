<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands\Handlers;

use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejection;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceAggregateRoot;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceRepository;
use JoelButcher\Billing\Core\CustomerBalance\Command\ApplyBalanceToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Command\CreditBalance;
use JoelButcher\Billing\Core\CustomerBalance\Command\DebitBalance;
use JoelButcher\Billing\Core\CustomerBalance\Command\DebitBalanceForCharge;
use JoelButcher\Billing\Core\CustomerBalance\Command\FailBalanceWithdrawal;
use JoelButcher\Billing\Core\CustomerBalance\Command\IngestGatewayApplication;
use JoelButcher\Billing\Core\CustomerBalance\Command\MarkBalanceWithdrawalPaid;
use JoelButcher\Billing\Core\CustomerBalance\Command\PushGatewayCredit;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReconcileMirror;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecordBalanceShortfall;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecordOwedPaidElsewhere;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecoverChargeback;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReleaseBalanceShortfall;
use JoelButcher\Billing\Core\CustomerBalance\Command\RequestBalanceWithdrawal;
use JoelButcher\Billing\Core\CustomerBalance\Command\RestoreChargebackRecovery;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReverseApplication;
use JoelButcher\Billing\Core\CustomerBalance\Command\SettleShortfallsFromCredit;
use JoelButcher\Billing\Core\CustomerBalance\Command\StopSettlingShortfallsFromCredit;
use JoelButcher\Billing\Core\CustomerBalance\Command\SubmitBalanceWithdrawal;
use JoelButcher\Billing\Core\CustomerBalance\Command\WriteOffOwed;
use JoelButcher\Billing\Core\CustomerBalance\Command\WriteOffShortfall;
use JoelButcher\Billing\Laravel\Commands\Addressing;
use JoelButcher\Billing\Laravel\Commands\CommandHandler;
use JoelButcher\Billing\Laravel\Exceptions\UnhandledCommand;
use Psr\Log\LoggerInterface;
use Superscript\Monads\Result\Result;

/**
 * Applies the CustomerBalance commands to balance streams.
 *
 * A balance has no creating command: its stream starts with the first credit, so every command
 * retrieves the balance (empty when nothing has been recorded yet), applies itself and persists.
 *
 * `ApplyBalanceToOrder`, `DebitBalanceForCharge` and `RequestBalanceWithdrawal` are answered with a
 * value. One the balance cannot cover is a `BalanceRejection`: nothing is recorded, nothing is
 * persisted, and the rejection is logged as a warning with its reason. A saga whose draw was
 * rejected keeps waiting, and the order's payment deadline still runs, so an order nobody pays
 * still expires.
 *
 * A saga's draw is applied under its effect's key, so applying the same effect again after a crash
 * spends nothing more.
 */
final readonly class CustomerBalanceHandler implements CommandHandler
{
    public function __construct(
        private CustomerBalanceRepository $balances,
        private LoggerInterface $logger,
    ) {}

    public function target(): string
    {
        return CustomerBalanceId::class;
    }

    public function handles(): array
    {
        return [
            CreditBalance::class,
            DebitBalance::class,
            DebitBalanceForCharge::class,
            ApplyBalanceToOrder::class,
            ReverseApplication::class,
            PushGatewayCredit::class,
            IngestGatewayApplication::class,
            ReconcileMirror::class,
            SettleShortfallsFromCredit::class,
            StopSettlingShortfallsFromCredit::class,
            RecordBalanceShortfall::class,
            ReleaseBalanceShortfall::class,
            WriteOffShortfall::class,
            RecoverChargeback::class,
            RestoreChargebackRecovery::class,
            RecordOwedPaidElsewhere::class,
            WriteOffOwed::class,
            RequestBalanceWithdrawal::class,
            SubmitBalanceWithdrawal::class,
            MarkBalanceWithdrawalPaid::class,
            FailBalanceWithdrawal::class,
        ];
    }

    public function handle(AggregateRootId $target, object $command, ?string $effectKey = null): void
    {
        if (
            ! $command instanceof CreditBalance
            && ! $command instanceof DebitBalance
            && ! $command instanceof DebitBalanceForCharge
            && ! $command instanceof ApplyBalanceToOrder
            && ! $command instanceof ReverseApplication
            && ! $command instanceof PushGatewayCredit
            && ! $command instanceof IngestGatewayApplication
            && ! $command instanceof ReconcileMirror
            && ! $command instanceof SettleShortfallsFromCredit
            && ! $command instanceof StopSettlingShortfallsFromCredit
            && ! $command instanceof RecordBalanceShortfall
            && ! $command instanceof ReleaseBalanceShortfall
            && ! $command instanceof WriteOffShortfall
            && ! $command instanceof RecoverChargeback
            && ! $command instanceof RestoreChargebackRecovery
            && ! $command instanceof RecordOwedPaidElsewhere
            && ! $command instanceof WriteOffOwed
            && ! $command instanceof RequestBalanceWithdrawal
            && ! $command instanceof SubmitBalanceWithdrawal
            && ! $command instanceof MarkBalanceWithdrawalPaid
            && ! $command instanceof FailBalanceWithdrawal
        ) {
            throw UnhandledCommand::for($command::class, $target::class);
        }

        Addressing::assertSame($target, $command->customerBalanceId, $command);
        $balance = $this->balances->retrieve($target);

        $answer = match (true) {
            $command instanceof ApplyBalanceToOrder => $balance->applyToOrder($command->orderId, $command->amount, $effectKey),
            $command instanceof DebitBalanceForCharge => $balance->debitFor($command->charge, $command->amount),
            $command instanceof RequestBalanceWithdrawal => $balance->requestWithdrawal($command->withdrawalId, $command->amount, $command->topUpCharge, $command->refundability),
            $command instanceof CreditBalance => $balance->credit($command->amount, $command->origin),
            $command instanceof DebitBalance => $balance->debit($command->amount),
            $command instanceof ReverseApplication => $balance->reverseApplication($command->orderId, $command->amount),
            $command instanceof PushGatewayCredit => $balance->pushGatewayCredit($command->amount, $command->origin, $command->customer),
            $command instanceof IngestGatewayApplication => $balance->ingestGatewayApplication($command->amount, $command->invoice, $command->gatewayEventId),
            $command instanceof ReconcileMirror => $balance->reconcileMirror($command->gatewayBalance),
            $command instanceof SettleShortfallsFromCredit => $balance->settleShortfallsFromCredit(),
            $command instanceof StopSettlingShortfallsFromCredit => $balance->stopSettlingShortfallsFromCredit(),
            $command instanceof RecordBalanceShortfall => $balance->recordShortfall($command->orderId, $command->amount),
            $command instanceof ReleaseBalanceShortfall => $balance->releaseShortfall($command->orderId, $command->reason),
            $command instanceof WriteOffShortfall => $balance->writeOffShortfall($command->orderId, $command->reference),
            $command instanceof RecoverChargeback => $balance->recoverChargeback($command->payment, $command->dispute, $command->claim),
            $command instanceof RestoreChargebackRecovery => $balance->restoreChargebackRecovery($command->payment, $command->dispute),
            $command instanceof RecordOwedPaidElsewhere => $balance->recordOwedPaidElsewhere($command->payment, $command->dispute, $command->amount, $command->reference),
            $command instanceof WriteOffOwed => $balance->writeOffOwed($command->payment, $command->dispute, $command->amount, $command->reference),
            $command instanceof SubmitBalanceWithdrawal => $balance->submitWithdrawal($command->withdrawalId, $command->ack),
            $command instanceof MarkBalanceWithdrawalPaid => $balance->markWithdrawalPaid($command->withdrawalId, $command->paidAt),
            $command instanceof FailBalanceWithdrawal => $balance->failWithdrawal($command->withdrawalId, $command->error, $command->failedAt),
        };

        if (
            $command instanceof ApplyBalanceToOrder
            || $command instanceof DebitBalanceForCharge
            || $command instanceof RequestBalanceWithdrawal
        ) {
            /** @var Result<Money, BalanceRejection> $answer */
            $this->persistUnlessRejected($balance, $answer, $command);

            return;
        }

        $this->balances->persist($balance);
    }

    /**
     * @param  Result<mixed, BalanceRejection>  $answer
     */
    private function persistUnlessRejected(
        CustomerBalanceAggregateRoot $balance,
        Result $answer,
        ApplyBalanceToOrder|DebitBalanceForCharge|RequestBalanceWithdrawal $command,
    ): void {
        $answer->match(
            fn (BalanceRejection $rejection) => $this->logger->warning(match (true) {
                $command instanceof ApplyBalanceToOrder => 'A balance application was refused.',
                $command instanceof DebitBalanceForCharge => 'A balance debit was refused.',
                $command instanceof RequestBalanceWithdrawal => 'A balance withdrawal was refused.',
            }, [
                'customer_balance_id' => $command->customerBalanceId->toString(),
                ...match (true) {
                    $command instanceof ApplyBalanceToOrder => ['order_id' => $command->orderId->toString()],
                    $command instanceof DebitBalanceForCharge => ['charge' => $command->charge->id],
                    $command instanceof RequestBalanceWithdrawal => ['withdrawal_id' => $command->withdrawalId->toString()],
                },
                'amount' => $command->amount->getAmount()->__toString(),
                'currency' => $command->amount->getCurrency()->getCurrencyCode(),
                'reason' => $rejection->reason->value,
                'message' => $rejection->message,
            ]),
            fn () => $this->balances->persist($balance),
        );
    }
}
