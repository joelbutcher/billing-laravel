<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Ports;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Ports\DatabaseIdempotencyGuard;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class DatabaseIdempotencyGuardTest extends TestCase
{
    public function test_it_is_the_bound_guard(): void
    {
        self::assertInstanceOf(DatabaseIdempotencyGuard::class, $this->resolve(IdempotencyGuard::class));
    }

    public function test_only_one_claim_wins(): void
    {
        $guard = $this->resolve(IdempotencyGuard::class);
        $key = IdempotencyKey::fromString('acme:evt_1');

        self::assertTrue($guard->claim($key));
        self::assertFalse($guard->claim($key));
    }

    public function test_a_claim_records_the_tenant_it_was_made_in(): void
    {
        $guard = $this->resolve(IdempotencyGuard::class);

        $this->resolve(TenantContext::class)->within(
            TenantId::fromString('tenant-1'),
            static fn (): bool => $guard->claim(IdempotencyKey::fromString('acme:evt_2')),
        );

        self::assertSame('tenant-1', DB::table('billing_idempotency_keys')->where('key', 'acme:evt_2')->value('tenant_id'));
    }
}
