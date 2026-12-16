<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process;

use Illuminate\Contracts\Events\Dispatcher;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Ports\DatabaseDeadlineScheduler;

/**
 * Carries out one effect a saga decided.
 *
 * - An AddressedCommand goes to the CommandBus, which applies a caused command inside
 *   CausationContext::within(), so the events it records carry the causation the saga waits for.
 * - A ScheduleDeadline goes to the scheduler addressed to the process that asked for it, and a
 *   CancelDeadline cancels by id.
 * - Anything else is a notification, published through Laravel's event dispatcher. Listen for the
 *   core's notification classes, such as FallbackPaymentMethodRequested, like any other event.
 *
 * It keeps no record of what it applied: the effect drain marks each row applied in the same
 * transaction, and that is what stops an effect being applied twice.
 */
final readonly class EffectApplier
{
    public function __construct(
        private CommandBus $commands,
        private DatabaseDeadlineScheduler $deadlines,
        private Dispatcher $events,
    ) {}

    /**
     * @param  non-empty-string  $key  the effect's own key, which a command is dispatched under
     */
    public function applyOne(object $effect, string $key): void
    {
        match (true) {
            $effect instanceof AddressedCommand => $this->commands->dispatch($effect, $key),
            $effect instanceof ScheduleDeadline => $this->deadlines->forProcess(
                $effect->process,
                fn () => $this->deadlines->schedule($effect->id(), $effect->at, $effect->firing()),
            ),
            $effect instanceof CancelDeadline => $this->deadlines->cancel($effect->id()),
            default => $this->events->dispatch($effect),
        };
    }
}
