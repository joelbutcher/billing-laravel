<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections;

use JoelButcher\Billing\Contracts\Shared\TenantId;

/**
 * Who a provider reference belongs to: the stream it was recorded against and that stream's
 * tenant. A webhook naming the reference is applied to that stream, inside that tenant.
 */
final readonly class RecordedReference
{
    /**
     * @param  non-empty-string  $stream
     */
    public function __construct(
        public string $stream,
        public TenantId $tenant,
    ) {}
}
