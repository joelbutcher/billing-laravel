<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands\Handlers;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceRepository;
use JoelButcher\Billing\Core\Financing\Command\EndLenderAdvanceEarly;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Core\Financing\Command\RecordAdvanceClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordCommissionClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordLenderCommission;
use JoelButcher\Billing\Core\Financing\Command\RefundAdvanceToLender;
use JoelButcher\Billing\Infra\Financing\LenderAdvance;
use JoelButcher\Billing\Laravel\Commands\Addressing;
use JoelButcher\Billing\Laravel\Commands\CommandHandler;
use JoelButcher\Billing\Laravel\Exceptions\UnhandledCommand;

/**
 * Applies the lender advance commands. `FundLenderAdvance` creates the stream; the others retrieve
 * the advance, record the money fact the lender stated and persist it.
 *
 * The agreement with the lender, and the decision that any of this happened, are the application's.
 */
final readonly class LenderAdvanceHandler implements CommandHandler
{
    public function __construct(private LenderAdvanceRepository $advances) {}

    public function target(): string
    {
        return LenderAdvanceId::class;
    }

    public function handles(): array
    {
        return [
            FundLenderAdvance::class,
            RecordLenderCommission::class,
            RecordCommissionClawback::class,
            RecordAdvanceClawback::class,
            RefundAdvanceToLender::class,
            EndLenderAdvanceEarly::class,
        ];
    }

    public function handle(AggregateRootId $target, object $command, ?string $effectKey = null): void
    {
        if ($command instanceof FundLenderAdvance) {
            Addressing::assertSame($target, $command->advanceId, $command);
            $this->advances->persist(LenderAdvance::fund($command));

            return;
        }

        if (
            ! $command instanceof RecordLenderCommission
            && ! $command instanceof RecordCommissionClawback
            && ! $command instanceof RecordAdvanceClawback
            && ! $command instanceof RefundAdvanceToLender
            && ! $command instanceof EndLenderAdvanceEarly
        ) {
            throw UnhandledCommand::for($command::class, $target::class);
        }

        Addressing::assertSame($target, $command->advanceId, $command);
        $advance = $this->advances->retrieve($target);

        match (true) {
            $command instanceof RecordLenderCommission => $advance->recordCommission($command->transactionId, $command->amount, $command->commission, $command->recordedAt),
            $command instanceof RecordCommissionClawback => $advance->recordCommissionClawback($command->transactionId, $command->amount, $command->clawback, $command->recordedAt),
            $command instanceof RecordAdvanceClawback => $advance->recordClawback($command->transactionId, $command->amount, $command->clawback, $command->recordedAt),
            $command instanceof RefundAdvanceToLender => $advance->refundToLender($command->transactionId, $command->gross, $command->taxes, $command->refund, $command->refundedAt),
            $command instanceof EndLenderAdvanceEarly => $advance->endEarly(
                $command->refundTransactionId,
                $command->clawbackTransactionId,
                $command->taken,
                $command->undone,
                $command->undoneTaxes,
                $command->ending,
                $command->reason,
                $command->endedAt,
            ),
        };

        $this->advances->persist($advance);
    }
}
