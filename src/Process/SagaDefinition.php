<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process;

use Closure;
use JoelButcher\Billing\Contracts\Process\ProcessManager;

/**
 * How to build one saga: fresh from null, or rebuilt around the state it last saved.
 *
 * The build closure carries whatever the saga needs besides its state, such as its time window,
 * so the runner and the process store never construct a saga themselves.
 *
 * ```php
 * new SagaDefinition(
 *     SendKeysProcess::class,
 *     static fn (?object $state): ProcessManager => new SendKeysProcess($state),
 * );
 * ```
 */
final readonly class SagaDefinition
{
    /**
     * @param  class-string<ProcessManager>  $class
     * @param  Closure(?object): ProcessManager  $build
     */
    public function __construct(
        public string $class,
        public Closure $build,
    ) {}
}
