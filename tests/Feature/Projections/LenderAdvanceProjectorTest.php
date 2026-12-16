<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceRepository;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Infra\Financing\LenderAdvance;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLenderAdvance;
use JoelButcher\Billing\Laravel\Tests\Feature\Commands\RecordingLogger;
use Psl\Collection\Vector;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class LenderAdvanceProjectorTest extends ProjectionTestCase
{
    public function test_an_advance_is_found_by_the_lender_s_reference(): void
    {
        $this->fund('advance-1', 'adv_1');

        $found = $this->resolve(GatewayReferences::class)->find(self::ref('adv_1'))->unwrap();
        self::assertSame('advance-1', $found->stream);
        self::assertSame('acme_lender', BillingLenderAdvance::query()->findOrFail('advance-1')->lender);
        self::assertSame(1_800_000_000, BillingLenderAdvance::query()->findOrFail('advance-1')->funded_at->getTimestamp());
    }

    public function test_a_reference_another_advance_already_holds_keeps_its_owner_and_is_logged(): void
    {
        $logger = new RecordingLogger;
        $this->application()->instance(LoggerInterface::class, $logger);
        $this->fund('advance-1', 'adv_1');

        $this->fund('advance-2', 'adv_1');

        self::assertSame('advance-1', $this->resolve(GatewayReferences::class)->find(self::ref('adv_1'))->unwrap()->stream);
        self::assertSame(2, BillingLenderAdvance::query()->count());
        self::assertSame([LogLevel::ERROR], array_column($logger->records, 'level'));
    }

    /**
     * @param  non-empty-string  $reference
     */
    private function fund(string $advance, string $reference): void
    {
        $id = LenderAdvanceId::fromString($advance);

        $this->recording(fn () => $this->resolve(LenderAdvanceRepository::class)->persist(LenderAdvance::fund(new FundLenderAdvance(
            $id,
            Provider::fromString('acme_lender'),
            new Vector([OrderId::fromString('ord-1')]),
            Money::of('100.00', 'GBP'),
            self::ref($reference),
            TransactionId::fromString('txn-'.$advance),
            Instant::of(1_800_000_000),
        ))));
        $this->project($id);
    }

    /**
     * @param  non-empty-string  $id
     */
    private static function ref(string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('acme_lender'), 'advance', $id);
    }
}
