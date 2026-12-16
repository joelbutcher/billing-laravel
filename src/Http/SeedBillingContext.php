<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Http;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Context\TenantResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs a request inside its tenant and its correlation.
 *
 * The tenant comes from the bound TenantResolver. The correlation is minted fresh for every
 * request, so each request starts a workflow of its own; ChargeCard still runs in
 * the workflow of the order it acts on. Both are restored when the request ends.
 *
 * With `billing.correlation.trust_header` set to true, a request's `X-Correlation-Id`
 * header is used instead, when it is a valid ULID, so a trusted client can tie several requests
 * into one workflow. **Leave it off for requests from the public**: a client could otherwise graft
 * a request onto another of its tenant's workflows.
 */
final readonly class SeedBillingContext
{
    public const string HEADER = 'X-Correlation-Id';

    public function __construct(
        private TenantResolver $resolver,
        private TenantContext $tenants,
        private CorrelationContext $correlations,
        private IdGenerator $ids,
        private Repository $config,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $correlation = CorrelationId::fromString($this->trustedHeader($request) ?? $this->ids->ulid());

        return $this->tenants->within(
            $this->resolver->resolve($request),
            fn (): Response => $this->correlations->within($correlation, static fn (): Response => $next($request)),
        );
    }

    /**
     * The request's correlation header, when headers are trusted and it holds a ULID.
     */
    private function trustedHeader(Request $request): ?string
    {
        if ($this->config->get('billing.correlation.trust_header') !== true) {
            return null;
        }

        $header = $request->headers->get(self::HEADER);

        return is_string($header) && Str::isUlid($header) ? $header : null;
    }
}
