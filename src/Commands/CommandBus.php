<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Infra\Shared\CausationContext;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;
use JoelButcher\Billing\Laravel\Exceptions\UnhandledCommand;
use Psl\Iter;

/**
 * Applies an addressed command to the stream it names: the one way into the aggregates.
 *
 * Each dispatch runs in one database transaction on the billing connection, so the events and their
 * outbox rows are written together or not at all. The handler is chosen by the type of the
 * command's target. A caused command is applied inside `CausationContext::within()`, so every event
 * it records carries the causation its saga waits for.
 *
 * Once the transaction commits, the bus queues `RelayMessages` to deliver what was recorded.
 *
 * **Refusals are not caught.** A command the aggregate refuses throws the core's exception, the
 * transaction rolls back and nothing is recorded or relayed. A command whose target type no handler
 * owns throws `UnhandledCommand`.
 */
final readonly class CommandBus
{
    /** @var list<CommandHandler> */
    private array $handlers;

    public function __construct(
        private ConnectionInterface $connection,
        private CausationContext $causation,
        private Dispatcher $jobs,
        private ?string $queueConnection,
        private ?string $queue,
        CommandHandler ...$handlers,
    ) {
        $this->handlers = array_values($handlers);
    }

    /**
     * @param  non-empty-string|null  $effectKey  the key of the saga effect that carries the command,
     *                                            or null for a command no saga issued
     */
    public function dispatch(AddressedCommand $command, ?string $effectKey = null): void
    {
        $handler = $this->handlerFor($command);
        $apply = static function () use ($handler, $command, $effectKey): void {
            $handler->handle($command->target, $command->command, $effectKey);
        };

        $this->connection->transaction(function () use ($command, $apply): void {
            if ($command->causation->isNone()) {
                $apply();

                return;
            }

            $this->causation->within($command->causation->unwrap(), $apply);
        });

        $this->jobs->dispatch((new RelayMessages($this->queueConnection, $this->queue))->afterCommit());
    }

    /**
     * @return list<CommandHandler>
     */
    public function handlers(): array
    {
        return $this->handlers;
    }

    private function handlerFor(AddressedCommand $command): CommandHandler
    {
        $class = $command->command::class;

        foreach ($this->handlers as $handler) {
            if (is_a($command->target, $handler->target()) && Iter\contains($handler->handles(), $class)) {
                return $handler;
            }
        }

        throw UnhandledCommand::for($class, $command->target::class);
    }
}
