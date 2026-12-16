<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Brick\DateTime\Instant;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\Gateways\WebhookIngestor;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use Psl\Vec;

final class WebhookIngestorTest extends GatewayTestCase
{
    public function test_a_redelivered_webhook_is_processed_once_and_logged_as_duplicate(): void
    {
        $payment = $this->chargedOrder();
        $ingestor = $this->resolve(WebhookIngestor::class);

        self::assertSame(WebhookOutcome::Processed, $ingestor->ingest($this->event('evt_1')));
        self::assertSame(WebhookOutcome::Duplicate, $ingestor->ingest($this->event('evt_1')));

        self::assertSame(['billing.payment.initiated', 'billing.payment.captured'], $this->eventsOn($payment->toString()));
        self::assertSame(['processed', 'duplicate'], DB::table('billing_webhooks')->orderBy('id')->pluck('status')->all());
        self::assertSame(['tenant-1', 'tenant-1'], DB::table('billing_webhooks')->orderBy('id')->pluck('tenant_id')->all());
    }

    public function test_the_capture_runs_in_the_payment_s_workflow_and_settles_the_order(): void
    {
        $payment = $this->chargedOrder();

        $this->resolve(WebhookIngestor::class)->ingest($this->event('evt_1'));
        $this->settle();

        $captured = Vec\filter($this->storedEvents(), static fn (array $event): bool => $event['event'] === 'billing.payment.captured');
        self::assertSame('corr-1', $captured[0]['correlation'] ?? null);
        self::assertContains('billing.order.marked_paid', $this->eventsOn('ord-1'));
        self::assertSame(['billing.payment.initiated', 'billing.payment.captured'], $this->eventsOn($payment->toString()));
    }

    public function test_an_unknown_reference_is_accepted_as_unmatched_and_a_later_redelivery_matches(): void
    {
        $this->application()->make('config')->set('billing.gateways.acme.verifier', RefusingVerifier::class);
        $payment = $this->chargedOrder();

        // The webhook names a charge whose acknowledgement has not been recorded yet.
        $this->postJson('/billing/webhooks/acme', self::succeeded('evt_9', 'ch_late'), ['X-Acme-Signature' => 'good'])->assertStatus(202);

        $webhook = DB::table('billing_webhooks')->sole();
        self::assertSame('unmatched', $webhook->status);
        self::assertNull($webhook->tenant_id);
        self::assertIsString($webhook->error);
        self::assertStringContainsString('ch_late', $webhook->error);
        self::assertSame(0, DB::table('billing_idempotency_keys')->count());
        self::assertSame(['billing.payment.initiated'], $this->eventsOn($payment->toString()));

        // The reference becomes known, and the provider redelivers.
        $references = $this->resolve(GatewayReferences::class);
        $this->as('tenant-1', 'corr-1', static fn () => $references->record(new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_late'), $payment));

        $this->postJson('/billing/webhooks/acme', self::succeeded('evt_9', 'ch_late'), ['X-Acme-Signature' => 'good'])->assertNoContent();

        self::assertSame(['unmatched', 'processed'], DB::table('billing_webhooks')->orderBy('id')->pluck('status')->all());
        self::assertSame(['billing.payment.initiated', 'billing.payment.captured'], $this->eventsOn($payment->toString()));
    }

    public function test_a_webhook_naming_nothing_the_adapter_models_is_ignored(): void
    {
        $outcome = $this->resolve(WebhookIngestor::class)->ingest(new RawGatewayEvent(
            Provider::fromString('acme'),
            'evt_1',
            'customer.updated',
            ['id' => 'evt_1'],
            Instant::of(1_800_000_000),
        ));

        self::assertSame(WebhookOutcome::Ignored, $outcome);
        self::assertSame(['ignored'], DB::table('billing_webhooks')->pluck('status')->all());
    }
}
