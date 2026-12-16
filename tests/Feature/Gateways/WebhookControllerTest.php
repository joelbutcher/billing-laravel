<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Illuminate\Support\Facades\DB;

final class WebhookControllerTest extends GatewayTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->application()->make('config')->set('billing.gateways.acme.verifier', RefusingVerifier::class);
    }

    public function test_a_bad_signature_is_refused_with_401(): void
    {
        $this->chargedOrder();

        $this->postJson('/billing/webhooks/acme', self::succeeded('evt_1'), ['X-Acme-Signature' => 'forged'])->assertUnauthorized();

        self::assertSame(0, DB::table('billing_webhooks')->count());
        self::assertSame(0, DB::table('billing_idempotency_keys')->count());
    }

    public function test_a_good_signature_is_processed_and_answered_with_204(): void
    {
        $this->chargedOrder();

        $this->postJson('/billing/webhooks/acme', self::succeeded('evt_1'), ['X-Acme-Signature' => 'good'])->assertNoContent();
        $this->postJson('/billing/webhooks/acme', self::succeeded('evt_1'), ['X-Acme-Signature' => 'good'])->assertNoContent();

        self::assertSame(['processed', 'duplicate'], DB::table('billing_webhooks')->orderBy('id')->pluck('status')->all());
    }

    public function test_a_provider_that_is_not_configured_is_not_found(): void
    {
        $this->postJson('/billing/webhooks/nobody', self::succeeded('evt_1'))->assertNotFound();
    }

    public function test_a_body_without_an_event_id_is_refused_as_unreadable(): void
    {
        $this->postJson('/billing/webhooks/acme', ['type' => 'charge.succeeded'], ['X-Acme-Signature' => 'good'])->assertStatus(400);

        self::assertSame(0, DB::table('billing_webhooks')->count());
    }
}
