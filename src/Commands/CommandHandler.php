<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands;

use EventSauce\EventSourcing\AggregateRootId;

/**
 * Applies the commands for one kind of stream to its aggregate.
 *
 * The command bus picks a handler by the type of the command's target, so each handler owns one
 * aggregate-root id type. Tag an application handler with
 * `BillingServiceProvider::COMMAND_HANDLERS_TAG` to route its commands through the same bus.
 */
interface CommandHandler
{
    /**
     * The aggregate-root id type this handler's commands are addressed to.
     *
     * @return class-string<AggregateRootId>
     */
    public function target(): string;

    /**
     * Every command class this handler applies.
     *
     * @return list<class-string>
     */
    public function handles(): array;

    /**
     * Applies the command to the stream named by the target, and persists what it records.
     *
     * A refused command throws the core's exception before anything is persisted.
     *
     * @param  non-empty-string|null  $effectKey  the key of the saga effect that carries the command. The
     *                                            same effect applied again carries the same key, so use it
     *                                            as the command's identity where the aggregate takes one
     */
    public function handle(AggregateRootId $target, object $command, ?string $effectKey = null): void;
}
