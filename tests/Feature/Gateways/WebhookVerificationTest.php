<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Laravel\BillingServiceProvider;
use JoelButcher\Billing\Laravel\Exceptions\MisconfiguredGateway;
use JoelButcher\Billing\Laravel\Exceptions\UnsignedWebhooksInProduction;
use JoelButcher\Billing\Laravel\Gateways\HmacWebhookSignature;
use Psl\Json;

final class WebhookVerificationTest extends GatewayTestCase
{
    private const string SECRET = 'whsec_test_secret';

    public function test_a_provider_without_a_verifier_refuses_every_webhook_with_401(): void
    {
        $this->chargedOrder();

        $this->postJson('/billing/webhooks/acme', self::succeeded('evt_1'))->assertUnauthorized();

        self::assertSame(0, DB::table('billing_webhooks')->count());
        self::assertSame(0, DB::table('billing_idempotency_keys')->count());
    }

    public function test_a_provider_whose_verifier_is_switched_off_accepts_unsigned_webhooks(): void
    {
        $this->configure(['verifier' => false]);
        $this->chargedOrder();

        $this->postJson('/billing/webhooks/acme', self::succeeded('evt_1'))->assertNoContent();

        self::assertSame(['processed'], DB::table('billing_webhooks')->pluck('status')->all());
    }

    public function test_a_good_hmac_signature_is_processed(): void
    {
        $this->signedWithHmac();
        $this->chargedOrder();
        $body = Json\encode(self::succeeded('evt_1'));

        $this->call('POST', '/billing/webhooks/acme', server: ['HTTP_X_BILLING_SIGNATURE' => hash_hmac('sha256', $body, self::SECRET), 'CONTENT_TYPE' => 'application/json'], content: $body)
            ->assertNoContent();

        self::assertSame(['processed'], DB::table('billing_webhooks')->pluck('status')->all());
    }

    public function test_a_bad_or_missing_hmac_signature_is_refused_with_401(): void
    {
        $this->signedWithHmac();
        $this->chargedOrder();
        $body = Json\encode(self::succeeded('evt_1'));

        // Signed with another secret, signed over another body, and not signed at all.
        $this->call('POST', '/billing/webhooks/acme', server: ['HTTP_X_BILLING_SIGNATURE' => hash_hmac('sha256', $body, 'another'), 'CONTENT_TYPE' => 'application/json'], content: $body)
            ->assertUnauthorized();
        $this->call('POST', '/billing/webhooks/acme', server: ['HTTP_X_BILLING_SIGNATURE' => hash_hmac('sha256', $body.' ', self::SECRET), 'CONTENT_TYPE' => 'application/json'], content: $body)
            ->assertUnauthorized();
        $this->call('POST', '/billing/webhooks/acme', server: ['CONTENT_TYPE' => 'application/json'], content: $body)
            ->assertUnauthorized();

        self::assertSame(0, DB::table('billing_webhooks')->count());
    }

    public function test_the_signature_header_is_configurable(): void
    {
        $this->signedWithHmac('X-Acme-Signature');
        $this->chargedOrder();
        $body = Json\encode(self::succeeded('evt_1'));
        $signature = hash_hmac('sha256', $body, self::SECRET);

        $this->call('POST', '/billing/webhooks/acme', server: ['HTTP_X_BILLING_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], content: $body)
            ->assertUnauthorized();
        $this->call('POST', '/billing/webhooks/acme', server: ['HTTP_X_ACME_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], content: $body)
            ->assertNoContent();
    }

    public function test_an_hmac_verifier_without_a_secret_fails_the_boot(): void
    {
        $this->configure(['verifier' => HmacWebhookSignature::class, 'signing' => ['secret' => '']]);

        $this->expectException(MisconfiguredGateway::class);
        $this->expectExceptionMessage('signing.secret');

        $this->application()->register(BillingServiceProvider::class, force: true);
    }

    public function test_switching_verification_off_refuses_to_boot_in_production(): void
    {
        $this->configure(['verifier' => false]);
        $this->application()->detectEnvironment(static fn (): string => 'production');

        $this->expectException(UnsignedWebhooksInProduction::class);
        $this->expectExceptionMessage('acme');

        $this->application()->register(BillingServiceProvider::class, force: true);
    }

    public function test_switching_verification_off_boots_outside_production(): void
    {
        $this->configure(['verifier' => false]);

        $this->application()->register(BillingServiceProvider::class, force: true);

        self::assertSame('testing', $this->application()->environment());
    }

    private function signedWithHmac(?string $header = null): void
    {
        $this->configure([
            'verifier' => HmacWebhookSignature::class,
            'signing' => ['secret' => self::SECRET, ...($header === null ? [] : ['header' => $header])],
        ]);
    }

    /**
     * @param  array<string, mixed>  $entry  merged into acme's gateway entry
     */
    private function configure(array $entry): void
    {
        $config = $this->application()->make('config');
        $acme = $config->get('billing.gateways.acme');

        $config->set('billing.gateways.acme', [...(is_array($acme) ? $acme : []), ...$entry]);
    }
}
