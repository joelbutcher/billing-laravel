<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Context;

use Closure;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Laravel\Exceptions\MissingCorrelationContext;

/**
 * The workflow the current unit of work belongs to, stamped on every message recorded inside it as
 * the `correlation_id` header.
 *
 * Prefer within(), which restores the previous correlation when the work returns or throws. A job
 * or relayed message restores the correlation it carries; a request gets a fresh one from the
 * SeedBillingContext middleware, or its trusted `X-Correlation-Id` header.
 */
final class CorrelationContext
{
    private ?CorrelationId $correlation = null;

    public function __construct(
        private readonly IdGenerator $ids,
    ) {}

    /**
     * @throws MissingCorrelationContext when nothing is set
     */
    public function current(): CorrelationId
    {
        return $this->correlation ?? throw MissingCorrelationContext::outsideAnyCorrelation();
    }

    /**
     * Runs the work inside the given correlation and returns what it returns.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function within(CorrelationId $correlation, Closure $work): mixed
    {
        $previous = $this->correlation;
        $this->correlation = $correlation;

        try {
            return $work();
        } finally {
            $this->correlation = $previous;
        }
    }

    /**
     * Returns the current correlation, first seeding a fresh one when nothing is set.
     *
     * **A correlation seeded here stays set** until something restores over it, so use it only at
     * the top of a unit of work that ends with the process, such as an Artisan command. Anything
     * that shares a worker with other work uses within().
     */
    public function begin(): CorrelationId
    {
        return $this->correlation ??= CorrelationId::fromString($this->ids->ulid());
    }
}
