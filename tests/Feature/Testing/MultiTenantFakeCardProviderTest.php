<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Testing;

use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Testing\FakeCardProvider;
use JoelButcher\Billing\Laravel\Tests\Feature\Delivery\MultiTenant;
use JoelButcher\Billing\Laravel\Tests\Feature\Projections\ProjectionTestCase;
use Psl\Json;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;

/**
 * Two tenants that reuse a payment id: the fake card provider reports each tenant's own charge.
 */
final class MultiTenantFakeCardProviderTest extends ProjectionTestCase
{
    use MultiTenant;

    private FakeCardProvider $card;

    protected function setUp(): void
    {
        parent::setUp();

        $this->card = FakeCardProvider::register($this->application());
        $this->charged('tenant-a', 'charge_a', '100.00');
        $this->charged('tenant-b', 'charge_b', '250.00');
    }

    public function test_the_fake_reports_the_charge_of_the_tenant_it_is_called_in(): void
    {
        $outcome = $this->resolve(TenantContext::class)->within(
            TenantId::fromString('tenant-b'),
            fn (): WebhookOutcome => $this->card->succeed(PaymentId::fromString('pay-1')),
        );

        self::assertSame(WebhookOutcome::Processed, $outcome);
        $webhook = DB::table('billing_webhooks')->sole();
        self::assertSame('tenant-b', $webhook->tenant_id ?? null);
        $payload = Json\decode(is_string($webhook->payload ?? null) ? $webhook->payload : '');
        self::assertIsArray($payload);
        self::assertSame('charge_b', $payload['reference'] ?? null);
        self::assertSame(25_000, $payload['amount'] ?? null);
    }

    public function test_outside_any_tenant_the_fake_does_not_guess_one(): void
    {
        $this->expectException(MissingTenantContext::class);

        $this->card->succeed(PaymentId::fromString('pay-1'));
    }

    /**
     * @param  non-empty-string  $reference
     */
    private function charged(string $tenant, string $reference, string $amount): void
    {
        $payment = PaymentId::fromString('pay-1');

        $this->resolve(TenantContext::class)->within(TenantId::fromString($tenant), function () use ($payment, $reference, $amount): void {
            $this->recording(function () use ($payment, $amount): void {
                $this->resolve(PaymentRepository::class)->persist(Payment::initiate(new InitiatePayment(
                    $payment,
                    MethodFamily::Instant,
                    Money::of($amount, 'GBP'),
                    $this->card->provider(),
                    new Some(OrderId::fromString('ord-1')),
                    new None,
                )));
            });
            $this->resolve(GatewayReferences::class)->record(new ExternalRef($this->card->provider(), 'charge', $reference), $payment);
            $this->project($payment);
        });
    }
}
