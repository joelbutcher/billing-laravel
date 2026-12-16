<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Commands;

use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Settlement\Command\IngestSettlementReport;

final class SettlementHandlerTest extends CommandTestCase
{
    public function test_ingesting_a_clean_report_records_the_match_the_fee_and_the_payout(): void
    {
        $settlement = SettlementId::fromString('settle-1');
        $charge = self::ref('acme', 'charge', 'ch_1');

        $this->dispatch($settlement, new IngestSettlementReport(
            $settlement,
            new SettlementReport(
                Provider::fromString('acme'),
                self::ref('acme', 'payout', 'po_1'),
                self::gbp('97.00'),
                self::at(0),
                new SettlementLine(SettlementLineType::Charge, $charge, self::gbp('100.00'), self::gbp('3.00')),
            ),
            ReconciliationFacts::of(new Transaction(
                TransactionId::fromString('txn-ch_1'),
                new Charge,
                self::gbp('100.00'),
                $charge,
                new Provenance(ProvenanceType::Payment, 'pay-1'),
                self::at(0),
            )),
        ));

        self::assertSame([
            'billing.settlement.report_ingested',
            'billing.settlement.line_matched',
            'billing.settlement.fee_recorded',
            'billing.settlement.payout_recorded',
        ], $this->recordedEvents());
    }
}
