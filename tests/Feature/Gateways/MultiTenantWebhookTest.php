<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\EventSourcing\TenantScopedIdEncoder;
use JoelButcher\Billing\Laravel\Gateways\WebhookIngestor;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Tests\Feature\Delivery\MultiTenant;
use Psl\Vec;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;

final class MultiTenantWebhookTest extends GatewayTestCase
{
    use MultiTenant;

    public function test_a_webhook_for_another_tenant_s_payment_runs_in_that_tenant(): void
    {
        $payment = $this->chargedOrder('ord-2', 'tenant-2', 'corr-2');

        // Webhooks arrive outside any tenant: the payment's reference says whose they are.
        $outcome = $this->resolve(WebhookIngestor::class)->ingest($this->event('evt_1'));

        self::assertSame(WebhookOutcome::Processed, $outcome);

        $captured = DB::table('billing_events')->where('aggregate_root_id', TenantScopedIdEncoder::for(TenantId::fromString('tenant-2'), $payment->toString()))->orderByDesc('id')->first();
        self::assertNotNull($captured);
        self::assertSame('tenant-2', $captured->tenant_id);
        self::assertSame('corr-2', $captured->correlation_id);
        self::assertSame(['tenant-2'], DB::table('billing_webhooks')->pluck('tenant_id')->all());
        self::assertSame(['tenant-2'], DB::table('billing_idempotency_keys')->pluck('tenant_id')->all());
    }

    public function test_a_webhook_runs_in_the_tenant_its_reference_was_recorded_under_when_two_tenants_share_a_stream_id(): void
    {
        $payment = $this->chargedOrder('ord-1', 'tenant-1', 'corr-1');
        $this->paymentInAnotherTenant($payment, 'tenant-2', 'corr-2', 'charge_99');

        $outcome = $this->resolve(WebhookIngestor::class)->ingest($this->event('evt_2', 'charge_99'));

        self::assertSame(WebhookOutcome::Processed, $outcome);
        self::assertSame(['billing.payment.initiated', 'billing.payment.captured'], $this->namesOn('tenant-2', $payment));
        self::assertSame(['billing.payment.initiated'], $this->namesOn('tenant-1', $payment));
        self::assertSame(['tenant-2'], DB::table('billing_webhooks')->pluck('tenant_id')->all());
    }

    public function test_a_reference_of_another_tenant_never_moves_this_tenant_s_money(): void
    {
        $payment = $this->chargedOrder('ord-1', 'tenant-1', 'corr-1');

        // A reference recorded under tenant-2 against a stream id only tenant-1 has used.
        $this->as('tenant-2', 'corr-2', fn () => $this->resolve(GatewayReferences::class)->record(
            new ExternalRef(Provider::fromString('acme'), 'charge', 'charge_99'),
            $payment,
        ));

        $outcome = $this->resolve(WebhookIngestor::class)->ingest($this->event('evt_2', 'charge_99'));

        self::assertSame(WebhookOutcome::Unmatched, $outcome);
        self::assertSame(['billing.payment.initiated'], $this->namesOn('tenant-1', $payment));
    }

    private function paymentInAnotherTenant(PaymentId $payment, string $tenant, string $correlation, string $charge): void
    {
        $order = $this->draft('ord-1', $tenant, $correlation);
        $this->place($order, $tenant, $correlation);
        $this->settle();

        $this->as($tenant, $correlation, function () use ($payment, $order, $charge): void {
            $this->resolve(CommandBus::class)->dispatch(AddressedCommand::of($payment, new InitiatePayment(
                $payment,
                MethodFamily::Instant,
                Money::of('100.00', 'GBP'),
                Provider::fromString('acme'),
                new Some($order),
                new None,
            )));
            $this->resolve(GatewayReferences::class)->record(new ExternalRef(Provider::fromString('acme'), 'charge', $charge), $payment);
        });
        $this->settle();
    }

    /**
     * @return list<string>
     */
    private function namesOn(string $tenant, PaymentId $payment): array
    {
        return Vec\map(
            DB::table('billing_events')->where('aggregate_root_id', TenantScopedIdEncoder::for(TenantId::fromString($tenant), $payment->toString()))->orderBy('id')->pluck('payload')->all(),
            static function (mixed $payload): string {
                $decoded = json_decode(is_string($payload) ? $payload : '', true, flags: JSON_THROW_ON_ERROR);
                $name = is_array($decoded) && is_array($decoded['headers'] ?? null) ? ($decoded['headers']['__event_type'] ?? '') : '';

                return is_string($name) ? $name : '';
            },
        );
    }
}
