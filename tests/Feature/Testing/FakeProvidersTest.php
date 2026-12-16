<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Testing;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Exceptions\FakeWebhookRefused;
use JoelButcher\Billing\Laravel\Exceptions\UnknownGatewayReference;
use JoelButcher\Billing\Laravel\Gateways\Checkout\AuthorizeCard;
use JoelButcher\Billing\Laravel\Gateways\Checkout\CollectByMandate;
use JoelButcher\Billing\Laravel\Gateways\Checkout\RefundPayment;
use JoelButcher\Billing\Laravel\Gateways\HmacWebhookSignature;
use JoelButcher\Billing\Laravel\Gateways\WebhookIngestor;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Testing\FakeCardProvider;
use JoelButcher\Billing\Laravel\Testing\FakeMandateProvider;
use JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd\EndToEndTestCase;
use JoelButcher\Billing\Laravel\Tests\Feature\Gateways\RefusingVerifier;
use Psl\Json;
use Psr\Clock\ClockInterface;

/**
 * Each request or simulation run registers a new fake over the same database, so a fake's
 * references and webhook ids must not repeat across instances, and a later instance must be able
 * to report what an earlier one acknowledged.
 */
final class FakeProvidersTest extends EndToEndTestCase
{
    public function test_a_later_card_provider_instance_neither_reuses_references_nor_webhook_ids(): void
    {
        $first = $this->placeOrder('ord-1');
        $this->payByCard($first, '125.00');

        $this->card = FakeCardProvider::register($this->application());
        $second = $this->placeOrder('ord-2');
        $payment = $this->chargeCard($second, '125.00')->unwrap();

        self::assertSame(WebhookOutcome::Processed, $this->card->succeed($payment));
        $this->settle();

        $this->assertRecorded('billing.payment.captured', static fn (object $event, string $stream): bool => $stream === $payment->toString());
        $this->assertRecorded('billing.order.marked_paid', static fn (object $event, string $stream): bool => $stream === $second->toString());
    }

    public function test_a_card_provider_instance_reports_a_charge_another_instance_took(): void
    {
        $order = $this->placeOrder();
        $payment = $this->chargeCard($order, '125.00')->unwrap();

        $later = FakeCardProvider::register($this->application());

        self::assertSame(WebhookOutcome::Processed, $later->succeed($payment));
        $this->settle();

        $this->assertRecorded('billing.payment.captured', static fn (object $event, string $stream): bool => $stream === $payment->toString());
    }

    public function test_a_card_provider_instance_reports_a_capture_another_instance_authorized(): void
    {
        $order = $this->placeOrder();
        $amount = Money::of('125.00', 'GBP');
        $checkout = $this->resolve(AuthorizeCard::class);
        $payment = $checkout->authorize($order, $amount, $this->card->provider(), new ExternalRef($this->card->provider(), 'card', 'tok_visa'), AuthorizationTerms::singleCapture($amount))->unwrap();
        $this->settle();

        $later = FakeCardProvider::register($this->application());
        $checkout->capture($payment, $amount)->unwrap();
        $this->settle();

        self::assertCount(1, $later->holds()->captures());
        self::assertSame('authorization', $later->holds()->captures()[0]->authorization->type);
        self::assertSame(WebhookOutcome::Processed, $later->captured($payment, $amount));
        $this->settle();

        $this->assertRecorded('billing.payment.captured', static fn (object $event, string $stream): bool => $stream === $payment->toString());
        $this->assertRecorded('billing.order.marked_paid', static fn (object $event, string $stream): bool => $stream === $order->toString());
    }

    public function test_a_capture_webhook_for_an_authorization_never_recorded_is_unmatched(): void
    {
        $outcome = $this->resolve(WebhookIngestor::class)->ingest(new RawGatewayEvent(
            $this->card->provider(),
            'fake_card_evt_unknown',
            'charge.captured',
            ['reference' => 'authorization_unknown', 'amount' => 1000, 'currency' => 'GBP'],
            Instants::now($this->resolve(ClockInterface::class)),
        ));

        self::assertSame(WebhookOutcome::Unmatched, $outcome);
        $this->assertNotRecorded('billing.payment.captured');

        try {
            $this->card->captured(PaymentId::fromString('pay-missing'), Money::of('10.00', 'GBP'));
            self::fail('Reporting a capture for a payment with no authorization should throw.');
        } catch (UnknownGatewayReference $unknown) {
            self::assertStringContainsString('pay-missing', $unknown->getMessage());
        }
    }

    public function test_a_card_provider_instance_reports_a_refund_another_instance_submitted(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '125.00');
        $refund = $this->resolve(RefundPayment::class)->refund($payment, Money::of('25.00', 'GBP'), RefundReason::Goodwill)->unwrap();
        $this->settle();

        $later = FakeCardProvider::register($this->application());
        self::assertSame(WebhookOutcome::Processed, $later->refundSucceeded($refund));
        $this->settle();

        $this->assertRecorded('billing.refund.succeeded', static fn (object $event, string $stream): bool => $stream === $refund->toString());
    }

    public function test_a_refund_webhook_for_a_refund_never_recorded_is_unmatched(): void
    {
        foreach (['refund.succeeded', 'refund.failed', 'refund.reversed'] as $i => $type) {
            $outcome = $this->resolve(WebhookIngestor::class)->ingest(new RawGatewayEvent(
                $this->card->provider(),
                "fake_card_evt_unknown_{$i}",
                $type,
                ['reference' => 'refund_unknown', 'amount' => 1000, 'currency' => 'GBP', 'reason' => 'charge_too_old'],
                Instants::now($this->resolve(ClockInterface::class)),
            ));

            self::assertSame(WebhookOutcome::Unmatched, $outcome);
        }

        $this->assertNotRecorded('billing.refund.succeeded');
        $this->assertNotRecorded('billing.refund.failed');
        $this->assertNotRecorded('billing.refund.reversed');

        foreach ([
            fn () => $this->card->refundSucceeded(RefundId::fromString('ref-missing')),
            fn () => $this->card->refundFailed(RefundId::fromString('ref-missing'), 'charge_too_old'),
            fn () => $this->card->refundReversed(RefundId::fromString('ref-missing'), 'account_closed'),
        ] as $report) {
            try {
                $report();
                self::fail('Reporting an outcome for a refund never submitted should throw.');
            } catch (UnknownGatewayReference $unknown) {
                self::assertStringContainsString('ref-missing', $unknown->getMessage());
            }
        }
    }

    public function test_a_mandate_provider_instance_reports_a_collection_another_instance_submitted(): void
    {
        $bank = FakeMandateProvider::register($this->application());
        $first = $bank->setUpMandate('cus-1');
        $order = $this->placeOrder();
        $payment = $this->resolve(CollectByMandate::class)->collect($order, Money::of('125.00', 'GBP'), $bank->provider(), $first)->unwrap();
        $this->settle();

        $later = FakeMandateProvider::register($this->application());
        $second = $later->setUpMandate('cus-1');
        self::assertNotSame($first->id, $second->id);
        self::assertSame('mandate', $second->type);

        self::assertSame(WebhookOutcome::Processed, $later->confirm($payment));
        $this->settle();

        $this->assertRecorded('billing.payment.confirmed', static fn (object $event, string $stream): bool => $stream === $payment->toString());
        $this->assertRecorded('billing.order.marked_paid', static fn (object $event, string $stream): bool => $stream === $order->toString());
    }

    public function test_a_collection_webhook_for_a_collection_never_recorded_is_unmatched(): void
    {
        $bank = FakeMandateProvider::register($this->application());

        foreach (['collection.confirmed', 'collection.failed', 'collection.disputed', 'dispute.resolved'] as $i => $type) {
            $outcome = $this->resolve(WebhookIngestor::class)->ingest(new RawGatewayEvent(
                $bank->provider(),
                "fake_mandate_evt_unknown_{$i}",
                $type,
                ['reference' => 'collection_unknown', 'amount' => 1000, 'currency' => 'GBP', 'reason' => 'refer_to_payer', 'outcome' => 'won'],
                Instants::now($this->resolve(ClockInterface::class)),
            ));

            self::assertSame(WebhookOutcome::Unmatched, $outcome);
        }

        $this->assertNotRecorded('billing.payment.confirmed');
        $this->assertNotRecorded('billing.payment.failed');
        $this->assertNotRecorded('billing.payment.disputed');

        foreach ([
            static fn () => $bank->confirm(PaymentId::fromString('pay-missing')),
            static fn () => $bank->fail(PaymentId::fromString('pay-missing'), 'refer_to_payer'),
            static fn () => $bank->indemnityClaim(PaymentId::fromString('pay-missing')),
            static fn () => $bank->resolveDispute(PaymentId::fromString('pay-missing'), won: true),
        ] as $report) {
            try {
                $report();
                self::fail('Reporting an outcome for a collection never submitted should throw.');
            } catch (UnknownGatewayReference $unknown) {
                self::assertStringContainsString('pay-missing', $unknown->getMessage());
            }
        }
    }

    public function test_the_fakes_sign_their_webhooks_and_a_later_instance_keeps_the_secret(): void
    {
        $config = $this->application()->make('config');
        $secret = $config->get('billing.gateways.fake_card.signing.secret');

        self::assertSame(HmacWebhookSignature::class, $config->get('billing.gateways.fake_card.verifier'));
        self::assertIsString($secret);
        self::assertNotSame('', $secret);

        $this->card = FakeCardProvider::register($this->application());
        self::assertSame($secret, $config->get('billing.gateways.fake_card.signing.secret'));

        // A simulated provider posting over HTTP signs its body the same way.
        $body = Json\encode(['id' => 'fake_card_evt_1', 'type' => 'charge.refunded']);
        $this->call('POST', '/billing/webhooks/fake_card', server: ['CONTENT_TYPE' => 'application/json'], content: $body)->assertUnauthorized();
        $this->call('POST', '/billing/webhooks/fake_card', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BILLING_SIGNATURE' => $this->card->signatureHeaders($body)['X-Billing-Signature'] ?? '',
        ], content: $body)->assertNoContent();
    }

    public function test_a_fake_s_webhook_that_its_verifier_refuses_is_not_ingested(): void
    {
        $order = $this->placeOrder();
        $payment = $this->chargeCard($order, '125.00')->unwrap();
        $this->application()->make('config')->set('billing.gateways.fake_card.verifier', RefusingVerifier::class);

        try {
            $this->card->succeed($payment);
            self::fail('A webhook its verifier refuses should not be ingested.');
        } catch (FakeWebhookRefused $refused) {
            self::assertStringContainsString('fake_card', $refused->getMessage());
        }

        $this->assertNotRecorded('billing.payment.captured');
    }
}
