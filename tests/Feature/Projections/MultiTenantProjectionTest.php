<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use EventSauce\EventSourcing\Message;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Context\TenantResolver;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use JoelButcher\Billing\Laravel\Projections\ProjectionRunner;

final class MultiTenantProjectionTest extends ProjectionTestCase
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

    public function test_each_message_is_projected_as_its_own_tenant(): void
    {
        $order = $this->placeOrderAs('tenant-a', 'ord-1');
        $runner = $this->resolve(ProjectionRunner::class);
        $messages = $this->streamAs('tenant-a', $order);

        // A worker still holding another tenant from earlier work.
        $this->resolve(TenantContext::class)->within(TenantId::fromString('tenant-b'), function () use ($runner, $messages): void {
            foreach ($messages as $message) {
                $runner->project($message);
            }

            self::assertSame('tenant-b', $this->resolve(TenantContext::class)->current()->toString());
        });

        self::assertSame('tenant-a', DB::table('billing_orders')->where('order_id', 'ord-1')->value('tenant_id'));
        self::assertSame(['tenant-a'], DB::table('billing_projected_messages')->distinct()->pluck('tenant_id')->all());
    }

    public function test_the_tenant_is_released_once_projection_returns(): void
    {
        $order = $this->placeOrderAs('tenant-a', 'ord-2');
        $runner = $this->resolve(ProjectionRunner::class);

        foreach ($this->streamAs('tenant-a', $order) as $message) {
            $runner->project($message);
        }

        $this->expectException(MissingTenantContext::class);

        $this->resolve(TenantContext::class)->current();
    }

    /**
     * @return list<Message>
     */
    private function streamAs(string $tenant, OrderId $order): array
    {
        return $this->resolve(TenantContext::class)->within(TenantId::fromString($tenant), fn (): array => $this->stream($order));
    }

    private function placeOrderAs(string $tenant, string $orderId): OrderId
    {
        return $this->resolve(TenantContext::class)->within(
            TenantId::fromString($tenant),
            fn (): OrderId => $this->placeOrder($orderId),
        );
    }
}
