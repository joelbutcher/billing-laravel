<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\Gateways\Checkout\CheckoutRefused;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Tests\Feature\Commands\RecordingLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Superscript\Monads\Option\Some;

final class ChargeCardTest extends GatewayTestCase
{
    public function test_a_gateway_refusal_fails_the_payment_and_returns_a_reason(): void
    {
        $order = $this->draft('ord-1');
        $this->place($order);
        $this->settle();
        $error = new GatewayError(Provider::fromString('acme'), 'card_declined', 'Your card was declined.', false, new Some('do_not_honor'));
        $this->acme->willDecline($error);

        $result = $this->charge($order);

        self::assertTrue($result->isErr());
        $refusal = $result->unwrapErr();
        self::assertInstanceOf(CheckoutRefused::class, $refusal);
        self::assertSame('Your card was declined.', $refusal->reason());
        self::assertSame($error, $refusal->error()->unwrap());

        $payments = $this->paymentStreams();
        self::assertCount(1, $payments);
        self::assertSame(['billing.payment.initiated', 'billing.payment.failed'], $this->eventsOn($payments[0]));
    }

    public function test_the_idempotency_key_reaches_the_gateway(): void
    {
        $payment = $this->chargedOrder();

        self::assertSame('charge:'.$payment->toString(), $this->acme->lastCharge()->idempotencyKey->toString());
        self::assertSame('tok_visa', $this->acme->lastCharge()->paymentMethod->id);
    }

    public function test_the_ack_s_reference_is_recorded_against_the_payment(): void
    {
        $payment = $this->chargedOrder();

        self::assertSame(
            $payment->toString(),
            $this->resolve(GatewayReferences::class)->find(new ExternalRef(Provider::fromString('acme'), 'charge', 'charge_1'))->unwrap()->stream,
        );
        self::assertSame(['billing.payment.initiated'], $this->eventsOn($payment->toString()));
    }

    public function test_a_charge_whose_reference_belongs_to_another_payment_is_refused_and_flagged_for_a_person(): void
    {
        $logger = new RecordingLogger;
        $this->application()->instance(LoggerInterface::class, $logger);
        $reference = new ExternalRef(Provider::fromString('acme'), 'charge', 'charge_1');
        $references = $this->resolve(GatewayReferences::class);
        $this->as('tenant-2', 'corr-2', static fn () => $references->record($reference, PaymentId::fromString('pay-other')));

        $order = $this->draft('ord-1');
        $this->place($order);
        $this->settle();
        $result = $this->charge($order);

        self::assertTrue($result->isErr());
        $refusal = $result->unwrapErr();
        self::assertInstanceOf(CheckoutRefused::class, $refusal);
        self::assertStringContainsString('payment went through', $refusal->reason());
        self::assertTrue($refusal->error()->isNone());

        // The provider took the money, so the payment is not failed: a person settles it.
        $payments = $this->paymentStreams();
        self::assertCount(1, $payments);
        self::assertSame(['billing.payment.initiated'], $this->eventsOn($payments[0]));

        $owner = $references->find($reference)->unwrap();
        self::assertSame('pay-other', $owner->stream);
        self::assertSame('tenant-2', $owner->tenant->toString());

        $critical = array_values(array_filter($logger->records, static fn (array $record): bool => $record['level'] === LogLevel::CRITICAL));
        self::assertCount(1, $critical);
        self::assertSame($payments[0], $critical[0]['context']['payment_id']);
        self::assertSame('charge_1', $critical[0]['context']['reference']);
        self::assertSame('pay-other', $critical[0]['context']['known_stream']);
    }

    public function test_an_order_the_adapter_has_never_seen_is_refused_without_charging(): void
    {
        $result = $this->charge(OrderId::fromString('ord-missing'));

        self::assertTrue($result->isErr());
        self::assertSame([], $this->acme->charges());
        self::assertSame([], $this->paymentStreams());
    }

    /**
     * @return list<string>
     */
    private function paymentStreams(): array
    {
        $streams = [];

        foreach ($this->storedEvents() as $event) {
            if ($event['event'] === 'billing.payment.initiated') {
                $streams[] = $event['stream'];
            }
        }

        return $streams;
    }
}
