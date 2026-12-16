<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Process\ConcurrentProcessModification;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Contracts\Process\StoredProcess;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Process\MessageCorrelation;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\ProcessContentionExhausted;
use JoelButcher\Billing\Laravel\Ports\ClaimedDeadline;
use Psl\Vec;

/**
 * Runs every registered saga a message concerns: correlate, route, load, resolve facts, handle,
 * then save the new state and its effects together.
 *
 * It applies nothing itself. The store commits each reaction's effects beside the state, and the
 * effect drain applies them from there in decision order.
 *
 * - A completed saga is finished for good: a late message, such as a deadline firing that raced
 *   the payment, is ignored.
 * - A message that leaves a saga it would have started exactly as it was, deciding nothing, is not
 *   saved, so a workflow does not collect empty processes for sagas it never involved.
 * - Losing the compare-and-set to another worker throws this decision away and handles the
 *   message again from the state that won. Losing on every attempt throws
 *   ProcessContentionExhausted rather than dropping the message.
 */
final readonly class ProcessRunner
{
    public function __construct(
        private SagaFactory $sagas,
        private DatabaseProcessStateStore $store,
        private FactResolver $facts,
        private TenantContext $tenants,
        private CorrelationContext $correlations,
        private int $maxAttempts = 3,
    ) {}

    /**
     * @throws ProcessContentionExhausted
     */
    public function handle(Message $message): void
    {
        foreach ($this->sagas->classes() as $class) {
            $header = $class::correlateBy()[$message->payload()::class] ?? null;

            if ($header === null) {
                continue;
            }

            foreach ($this->keysFor($class, $message, $header) as $key) {
                $this->run($key, $message, 1);
            }
        }
    }

    /**
     * Delivers a claimed deadline back to the process that asked for it, as a message stamped with
     * that process's tenant and correlation and recorded at $now. Its event id is the deadline id,
     * so a redelivered firing produces the same effect keys.
     *
     * @throws ProcessContentionExhausted
     */
    public function fire(ClaimedDeadline $claim, Instant $now): void
    {
        $process = $claim->process;
        $message = new Message($claim->firing, [
            Header::EVENT_ID => $claim->firing->deadline->toString(),
            MessageHeaders::TENANT_ID => $process->tenant->toString(),
            MessageHeaders::CORRELATION_ID => $process->correlation->toString(),
        ]);
        $message = $message->withTimeOfRecording(Instants::toNative($now));

        $this->tenants->within($process->tenant, fn () => $this->correlations->within(
            $process->correlation,
            fn () => $this->handle($message),
        ));
    }

    /**
     * @param  class-string<ProcessManager>  $class
     * @param  non-empty-string  $header
     * @return list<ProcessStateKey>
     */
    private function keysFor(string $class, Message $message, string $header): array
    {
        $route = $class::route($message);
        $workflow = MessageCorrelation::keyFor($class::type(), $message, $header);

        return match ($route->kind) {
            ProcessRouteKind::None => [],
            ProcessRouteKind::Unscoped => [$workflow],
            ProcessRouteKind::Scoped => Vec\map($route->scopes, $workflow->withScope(...)),
            ProcessRouteKind::Workflow => Vec\map($this->store->scopesIn($workflow), $workflow->withScope(...)),
        };
    }

    private function run(ProcessStateKey $key, Message $message, int $attempt): void
    {
        $stored = $this->store->load($key);
        $process = $stored->mapOrElse(
            fn (): ProcessManager => $this->sagas->fresh($key->type),
            static fn (StoredProcess $saved): ProcessManager => $saved->process,
        );
        $version = $stored->mapOrElse(
            static fn (): int => ProcessStateStore::NEW_PROCESS,
            static fn (StoredProcess $saved): int => $saved->version,
        );

        if ($process->isComplete()) {
            return;
        }

        $facts = $process->requires($message)->mapOrElse(
            static fn (): ProcessFacts => ProcessFacts::none(),
            fn (FactRequest $request): ProcessFacts => $this->facts->resolve($request),
        );

        $process->handle(new ProcessInput($key, $message, $facts));
        $reaction = $process->reaction();

        if ($version === ProcessStateStore::NEW_PROCESS && $reaction->isEmpty() && $this->untouched($key, $process)) {
            return;
        }

        $this->store->save($key, $process, $version, $reaction)->match(
            err: function (ConcurrentProcessModification $clash) use ($key, $message, $attempt): void {
                if ($attempt >= $this->maxAttempts) {
                    throw ProcessContentionExhausted::after($attempt, $clash->message());
                }

                $this->run($key, $message, $attempt + 1);
            },
            ok: static fn (): null => null,
        );
    }

    private function untouched(ProcessStateKey $key, ProcessManager $process): bool
    {
        return $process->state() == $this->sagas->fresh($key->type)->state();
    }
}
