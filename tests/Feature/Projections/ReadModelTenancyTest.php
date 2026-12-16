<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Context\TenantResolver;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class ReadModelTenancyTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('billing.tenancy.mode', 'multi');
        $app->singleton(TenantResolver::class, static fn (): TenantResolver => new class implements TenantResolver
        {
            public function resolve(Request $request): TenantId
            {
                return TenantId::fromString('tenant-a');
            }
        });
    }

    public function test_a_read_model_sees_only_the_current_tenant_s_rows(): void
    {
        DB::table('billing_orders')->insert([$this->order('ord-a', 'tenant-a'), $this->order('ord-b', 'tenant-b')]);

        $visible = $this->resolve(TenantContext::class)->within(
            TenantId::fromString('tenant-a'),
            static fn (): array => BillingOrder::query()->pluck('order_id')->all(),
        );

        self::assertSame(['ord-a'], $visible);
    }

    public function test_reading_outside_any_tenant_is_refused(): void
    {
        $this->expectException(MissingTenantContext::class);

        BillingOrder::query()->count();
    }

    /**
     * @return array<string, int|string>
     */
    private function order(string $orderId, string $tenant): array
    {
        return [
            'order_id' => $orderId,
            'customer_id' => 'cus-1',
            'currency' => 'GBP',
            'status' => 'drafted',
            'amount_due' => 0,
            'amount_allocated' => 0,
            'tenant_id' => $tenant,
        ];
    }
}
