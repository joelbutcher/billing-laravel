<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands\Handlers;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementRepository;
use JoelButcher\Billing\Core\Settlement\Command\IngestSettlementReport;
use JoelButcher\Billing\Infra\Settlement\Settlement;
use JoelButcher\Billing\Laravel\Commands\Addressing;
use JoelButcher\Billing\Laravel\Commands\CommandHandler;
use JoelButcher\Billing\Laravel\Exceptions\UnhandledCommand;

/**
 * Applies `IngestSettlementReport`, which creates a settlement stream and reconciles the report
 * against the ledger facts the command carries. The bound IdGenerator names the fee and payout
 * transactions the reconciliation records.
 */
final readonly class SettlementHandler implements CommandHandler
{
    public function __construct(
        private SettlementRepository $settlements,
        private IdGenerator $ids,
    ) {}

    public function target(): string
    {
        return SettlementId::class;
    }

    public function handles(): array
    {
        return [IngestSettlementReport::class];
    }

    public function handle(AggregateRootId $target, object $command, ?string $effectKey = null): void
    {
        if (! $command instanceof IngestSettlementReport) {
            throw UnhandledCommand::for($command::class, $target::class);
        }

        Addressing::assertSame($target, $command->settlementId, $command);

        $this->settlements->persist(Settlement::ingest(
            $command->settlementId,
            $command->report,
            $this->ids,
            $command->facts,
        ));
    }
}
