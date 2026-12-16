<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Context;

use Closure;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;

/**
 * The tenant the current unit of work belongs to.
 *
 * It is a container singleton, so on a long-lived worker it outlives any one job. Set it only with
 * within(), which restores whatever was there before once the work returns or throws: one job's
 * tenant can then never be stamped on the next job's messages.
 */
final class TenantContext
{
    private ?TenantId $tenant = null;

    public function __construct(
        private readonly TenancyMode $mode,
    ) {}

    /**
     * The tenant set by the innermost within(). In single-tenant mode, with nothing set, it is
     * TenantId::single().
     *
     * @throws MissingTenantContext in multi-tenant mode when nothing is set
     */
    public function current(): TenantId
    {
        if ($this->tenant !== null) {
            return $this->tenant;
        }

        return $this->mode === TenancyMode::Single
            ? TenantId::single()
            : throw MissingTenantContext::outsideAnyTenant();
    }

    /**
     * Runs the work as the given tenant and returns what it returns.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function within(TenantId $tenant, Closure $work): mixed
    {
        $previous = $this->tenant;
        $this->tenant = $tenant;

        try {
            return $work();
        } finally {
            $this->tenant = $previous;
        }
    }
}
