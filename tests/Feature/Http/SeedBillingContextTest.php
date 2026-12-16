<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Context\TenantResolver;
use JoelButcher\Billing\Laravel\Exceptions\MissingCorrelationContext;
use JoelButcher\Billing\Laravel\Http\SeedBillingContext;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class SeedBillingContextTest extends TestCase
{
    private const string ULID = '01JBQ7Z5W0X8M2N4P6R8T0V2X4';

    public function test_the_request_runs_inside_the_resolved_tenant_and_a_fresh_correlation(): void
    {
        $this->application()->instance(TenantResolver::class, new readonly class implements TenantResolver
        {
            public function resolve(Request $request): TenantId
            {
                return TenantId::fromString('tenant-from-request');
            }
        });

        [$tenant, $correlation] = $this->seen($this->request());

        self::assertSame('tenant-from-request', $tenant);
        self::assertSame(26, strlen($correlation));

        $this->expectException(MissingCorrelationContext::class);

        $this->resolve(CorrelationContext::class)->current();
    }

    public function test_the_correlation_header_is_ignored_by_default(): void
    {
        [, $correlation] = $this->seen($this->request(self::ULID));

        self::assertNotSame(self::ULID, $correlation);
        self::assertSame(26, strlen($correlation));
    }

    public function test_a_trusted_correlation_header_carrying_a_ulid_is_used(): void
    {
        $this->application()->make('config')->set('billing.correlation.trust_header', true);

        self::assertSame(self::ULID, $this->seen($this->request(self::ULID))[1]);
    }

    public function test_a_trusted_correlation_header_that_is_not_a_ulid_is_replaced_by_a_fresh_one(): void
    {
        $this->application()->make('config')->set('billing.correlation.trust_header', true);

        foreach (['corr-from-header', self::ULID.'0', ''] as $header) {
            [, $correlation] = $this->seen($this->request($header));

            self::assertNotSame($header, $correlation);
            self::assertSame(26, strlen($correlation));
        }
    }

    public function test_only_a_true_trust_flag_trusts_the_header(): void
    {
        $this->application()->make('config')->set('billing.correlation.trust_header', 'yes');

        self::assertNotSame(self::ULID, $this->seen($this->request(self::ULID))[1]);
    }

    private function request(?string $correlation = null): Request
    {
        $request = Request::create('/checkout');

        if ($correlation !== null) {
            $request->headers->set('X-Correlation-Id', $correlation);
        }

        return $request;
    }

    /**
     * @return array{string, string} the tenant and correlation the request ran inside
     */
    private function seen(Request $request): array
    {
        $seen = ['', ''];
        $this->resolve(SeedBillingContext::class)->handle($request, function () use (&$seen): Response {
            $seen = [
                $this->resolve(TenantContext::class)->current()->toString(),
                $this->resolve(CorrelationContext::class)->current()->toString(),
            ];

            return new Response;
        });

        return $seen;
    }
}
