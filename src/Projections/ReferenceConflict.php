<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections;

use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\TenantId;

/**
 * A provider reference that was asked to belong to a second stream or tenant. The reference keeps
 * its first owner; this names both, so the conflict can be logged or raised.
 */
final readonly class ReferenceConflict
{
    public function __construct(
        public ExternalRef $ref,
        public string $knownStream,
        public TenantId $knownTenant,
        public string $stream,
        public TenantId $tenant,
    ) {}

    /**
     * The conflict as log context: the reference, then its owner and the stream it was refused for.
     *
     * @return array{provider: string, kind: string, reference: string, known_stream: string, known_tenant: string, stream: string, tenant: string}
     */
    public function context(): array
    {
        return [
            'provider' => $this->ref->provider->toString(),
            'kind' => $this->ref->type,
            'reference' => $this->ref->id,
            'known_stream' => $this->knownStream,
            'known_tenant' => $this->knownTenant->toString(),
            'stream' => $this->stream,
            'tenant' => $this->tenant->toString(),
        ];
    }
}
