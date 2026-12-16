<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands\Handlers;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementRepository;
use JoelButcher\Billing\Core\Financing\Command\IngestLenderStatement;
use JoelButcher\Billing\Infra\Financing\LenderStatement;
use JoelButcher\Billing\Laravel\Commands\Addressing;
use JoelButcher\Billing\Laravel\Commands\CommandHandler;
use JoelButcher\Billing\Laravel\Exceptions\UnhandledCommand;

/**
 * Applies `IngestLenderStatement`, which creates a statement stream and reconciles the lender's
 * lines against the ledger facts the command carries.
 */
final readonly class LenderStatementHandler implements CommandHandler
{
    public function __construct(private LenderStatementRepository $statements) {}

    public function target(): string
    {
        return LenderStatementId::class;
    }

    public function handles(): array
    {
        return [IngestLenderStatement::class];
    }

    public function handle(AggregateRootId $target, object $command, ?string $effectKey = null): void
    {
        if (! $command instanceof IngestLenderStatement) {
            throw UnhandledCommand::for($command::class, $target::class);
        }

        Addressing::assertSame($target, $command->statementId, $command);

        $this->statements->persist(LenderStatement::ingest($command));
    }
}
