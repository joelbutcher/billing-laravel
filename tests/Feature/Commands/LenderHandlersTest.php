<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Commands;

use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementFacts;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\EndLenderAdvanceEarly;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Core\Financing\Command\IngestLenderStatement;
use JoelButcher\Billing\Core\Financing\Command\RecordAdvanceClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordCommissionClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordLenderCommission;
use JoelButcher\Billing\Core\Financing\Command\RefundAdvanceToLender;
use JoelButcher\Billing\Laravel\Exceptions\MisaddressedCommand;
use Psl\Collection\Vector;

final class LenderHandlersTest extends CommandTestCase
{
    public function test_every_fact_about_an_advance_is_recorded_on_its_stream(): void
    {
        $advance = LenderAdvanceId::fromString('advance-1');

        $this->dispatch(
            $advance,
            $this->fund($advance),
            new RecordLenderCommission($advance, self::txn('commission'), self::gbp('9.00'), self::ref('acme_lender', 'commission', 'com_1'), self::at(1)),
            new RecordCommissionClawback($advance, self::txn('commission-clawback'), self::gbp('4.00'), self::ref('acme_lender', 'commission_clawback', 'com_2'), self::at(2)),
            new RecordAdvanceClawback($advance, self::txn('clawback'), self::gbp('10.00'), self::ref('acme_lender', 'clawback', 'claw_1'), self::at(3)),
            new RefundAdvanceToLender($advance, self::txn('refund'), self::gbp('20.00'), [], self::ref('acme_lender', 'refund', 'ref_1'), self::at(4)),
            new EndLenderAdvanceEarly($advance, self::txn('ending-refund'), self::txn('ending-clawback'), self::gbp('70.00'), self::gbp('30.00'), self::gbp('40.00'), [], self::ref('acme_lender', 'ending', 'end_1'), EndingReason::defaulted(), self::at(5)),
        );

        self::assertSame([
            'billing.lender_advance.funded',
            'billing.lender_advance.commission_recorded',
            'billing.lender_advance.commission_clawback_recorded',
            'billing.lender_advance.clawback_recorded',
            'billing.lender_advance.refunded_to_lender',
            'billing.lender_advance.ended_early',
        ], $this->recordedEvents('advance-1'));
    }

    public function test_a_statement_is_ingested_and_its_net_recorded(): void
    {
        $lender = Provider::fromString('acme_lender');
        $statement = LenderStatementId::fromString('stmt-1');

        $this->dispatch($statement, new IngestLenderStatement(
            $statement,
            new LenderStatementReport($lender, 'STMT-1', self::gbp('100.00'), self::at(1), new LenderStatementLine(self::ref('acme_lender', 'advance', 'adv_1'), self::gbp('100.00'))),
            self::txn('net'),
            LenderStatementFacts::of(),
        ));

        $events = $this->recordedEvents('stmt-1');
        self::assertSame('billing.lender_statement.ingested', $events[0]);
        self::assertContains('billing.lender_statement.discrepancy_detected', $events);
        self::assertContains('billing.lender_statement.net_recorded', $events);
    }

    public function test_a_command_naming_another_advance_is_refused(): void
    {
        $this->expectException(MisaddressedCommand::class);

        $this->dispatch(LenderAdvanceId::fromString('advance-2'), $this->fund(LenderAdvanceId::fromString('advance-1')));
    }

    private function fund(LenderAdvanceId $advance): FundLenderAdvance
    {
        return new FundLenderAdvance(
            $advance,
            Provider::fromString('acme_lender'),
            new Vector([OrderId::fromString('ord-1')]),
            self::gbp('100.00'),
            self::ref('acme_lender', 'advance', 'adv_1'),
            self::txn('advance'),
            self::at(0),
        );
    }

    /**
     * @param  non-empty-string  $id
     */
    private static function txn(string $id): TransactionId
    {
        return TransactionId::fromString('txn-'.$id);
    }
}
