<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Gateways\Checkout\AuthorizeCard;
use JoelButcher\Billing\Laravel\Gateways\Checkout\CheckoutRefused;
use JoelButcher\Billing\Laravel\Gateways\WebhookIngestor;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Projections\Models\BillingPayment;
use JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd\EndToEndTestCase;
use Psl\Json;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;
use Superscript\Monads\Result\Result;

final class AuthorizeCardTest extends EndToEndTestCase
{
    public function test_a_partial_single_capture_leaves_nothing_to_void(): void
    {
        $order = $this->placeOrder();
        $payment = $this->authorize($order, '100.00')->unwrap();

        self::assertTrue($this->checkout()->capture($payment, Money::of('70.00', 'GBP'))->isOk());
        $this->settle();
        self::assertSame(7000, $this->paymentRow($payment)->capture_requested);

        self::assertSame(WebhookOutcome::Processed, $this->card->captured($payment, Money::of('70.00', 'GBP')));
        $this->settle();

        self::assertSame(
            ['billing.payment.initiated', 'billing.payment.authorized', 'billing.payment.capture_requested', 'billing.payment.captured'],
            $this->eventsOn($payment),
        );
        $this->assertRecorded('billing.payment.captured', static fn (object $event, string $stream): bool => $event instanceof PaymentCaptured
            && $stream === $payment->toString()
            && $event->amount->isEqualTo(Money::of('70.00', 'GBP')));
        self::assertSame(7000, BillingOrder::query()->findOrFail($order->toString())->amount_allocated);

        $row = $this->paymentRow($payment);
        self::assertSame(PaymentState::Captured->value, $row->status);
        self::assertNull($row->capture_requested);

        // The capture was for less than the hold, and in a single-capture programme that releases
        // the rest: there is nothing left to void, so the provider is not asked to.
        $void = $this->checkout()->void($payment);
        self::assertTrue($void->isErr());
        self::assertStringContainsString('no uncaptured authorization to void', $void->unwrapErr()->reason());
        self::assertSame([], $this->card->holds()->voids());

        $authorization = $this->card->holds()->captures()[0]->authorization;
        self::assertSame('authorization', $authorization->type);
        self::assertSame('70.00', (string) $this->card->holds()->captures()[0]->amount->getAmount());
    }

    public function test_a_hold_that_survives_a_partial_capture_is_not_voided(): void
    {
        $order = $this->placeOrder();
        $payment = $this->authorize($order, '100.00', surviving: true)->unwrap();

        $this->checkout()->capture($payment, Money::of('70.00', 'GBP'))->unwrap();
        $this->settle();
        self::assertSame(WebhookOutcome::Processed, $this->card->captured($payment, Money::of('70.00', 'GBP')));
        $this->settle();
        self::assertSame(PaymentState::Captured->value, $this->paymentRow($payment)->status);

        // The rest of the hold is still drawable, but a void only releases an authorization
        // nothing has been captured from.
        $void = $this->checkout()->void($payment);
        self::assertTrue($void->isErr());
        self::assertSame(
            "The payment {$payment->toString()} has no uncaptured authorization to void.",
            $void->unwrapErr()->reason(),
        );
        self::assertSame([], $this->card->holds()->voids());
        $this->assertNotRecorded('billing.payment.voided');

        // The rest stays available to capture.
        self::assertTrue($this->checkout()->capture($payment, Money::of('30.00', 'GBP'))->isOk());
    }

    public function test_an_authorization_that_is_voided_releases_the_hold(): void
    {
        $order = $this->placeOrder();
        $payment = $this->authorize($order, '100.00')->unwrap();

        self::assertTrue($this->checkout()->void($payment)->isOk());
        $this->settle();

        self::assertSame(['billing.payment.initiated', 'billing.payment.authorized', 'billing.payment.voided'], $this->eventsOn($payment));
        self::assertCount(1, $this->card->holds()->voids());
        self::assertSame(
            $payment->toString(),
            $this->resolve(GatewayReferences::class)->find($this->card->holds()->voids()[0])->unwrap()->stream,
        );
        self::assertSame(PaymentState::Voided->value, $this->paymentRow($payment)->status);
        self::assertSame(0, BillingOrder::query()->findOrFail($order->toString())->amount_allocated);
    }

    public function test_an_authorization_is_opened_in_the_auth_capture_family_with_a_keyed_request(): void
    {
        $order = $this->placeOrder();
        $payment = $this->authorize($order, '100.00')->unwrap();

        $request = $this->card->holds()->authorizations()[0];
        self::assertSame('authorize:'.$payment->toString(), $request->idempotencyKey->toString());
        self::assertSame('tok_visa', $request->paymentMethod->id);
        self::assertSame(MethodFamily::AuthCapture->value, $this->paymentRow($payment)->family);
        self::assertSame(PaymentState::Authorized->value, $this->paymentRow($payment)->status);
        self::assertSame([], $this->card->gateway()->charges());
    }

    public function test_a_declined_authorization_is_refused_and_the_payment_failed(): void
    {
        $order = $this->placeOrder();
        $error = new GatewayError($this->card->provider(), 'card_declined', 'Your card was declined.', false, new Some('do_not_honor'));
        $this->card->refuseNextAuthorization($error);

        $result = $this->authorize($order, '100.00');

        self::assertTrue($result->isErr());
        $refusal = $result->unwrapErr();
        self::assertSame('Your card was declined.', $refusal->reason());
        self::assertSame($error, $refusal->error()->unwrap());
        $this->assertRecorded('billing.payment.failed');
        $this->assertNotRecorded('billing.payment.authorized');

        // The refusal was for that authorization only.
        self::assertTrue($this->authorize($order, '100.00')->isOk());
    }

    public function test_a_capture_the_provider_refuses_is_refused_and_leaves_the_payment_authorized(): void
    {
        $order = $this->placeOrder();
        $payment = $this->authorize($order, '100.00')->unwrap();
        $error = new GatewayError($this->card->provider(), 'capture_failed', 'The hold could not be captured.', true, new None);
        $this->card->refuseNextCapture($error);

        $capture = $this->checkout()->capture($payment, Money::of('100.00', 'GBP'));
        $this->settle();

        self::assertTrue($capture->isErr());
        self::assertSame('The hold could not be captured.', $capture->unwrapErr()->reason());
        self::assertSame($error, $capture->unwrapErr()->error()->unwrap());
        $this->assertNotRecorded('billing.payment.captured');
        $row = $this->paymentRow($payment);
        self::assertSame(PaymentState::Authorized->value, $row->status);
        // The refused instruction stays recorded until a later capture lands.
        self::assertSame(10000, $row->capture_requested);

        // The refusal was for that capture only.
        self::assertTrue($this->checkout()->capture($payment, Money::of('100.00', 'GBP'))->isOk());
        $this->settle();
        self::assertSame(WebhookOutcome::Processed, $this->card->captured($payment, Money::of('100.00', 'GBP')));
        $this->settle();
        $row = $this->paymentRow($payment);
        self::assertSame(PaymentState::Captured->value, $row->status);
        self::assertNull($row->capture_requested);
    }

    public function test_a_void_the_provider_refuses_is_refused_and_leaves_the_payment_authorized(): void
    {
        $order = $this->placeOrder();
        $payment = $this->authorize($order, '100.00')->unwrap();
        $error = new GatewayError($this->card->provider(), 'void_failed', 'The hold could not be released.', true, new None);
        $this->card->refuseNextVoid($error);

        $void = $this->checkout()->void($payment);
        $this->settle();

        self::assertTrue($void->isErr());
        self::assertSame('The hold could not be released.', $void->unwrapErr()->reason());
        self::assertSame($error, $void->unwrapErr()->error()->unwrap());
        $this->assertNotRecorded('billing.payment.voided');
        self::assertSame(PaymentState::Authorized->value, $this->paymentRow($payment)->status);

        // The refusal was for that void only.
        self::assertTrue($this->checkout()->void($payment)->isOk());
        $this->settle();
        self::assertSame(PaymentState::Voided->value, $this->paymentRow($payment)->status);
    }

    public function test_a_redelivered_capture_webhook_changes_nothing(): void
    {
        $order = $this->placeOrder();
        $payment = $this->authorize($order, '100.00')->unwrap();
        $this->checkout()->capture($payment, Money::of('70.00', 'GBP'))->unwrap();
        $this->settle();
        self::assertSame(WebhookOutcome::Processed, $this->card->captured($payment, Money::of('70.00', 'GBP')));
        $this->settle();

        /** @var object{event_id: non-empty-string, type: non-empty-string, payload: string} $delivered */
        $delivered = DB::table(WebhookIngestor::LOG_TABLE)->where('type', 'charge.captured')->sole();
        $payload = Json\decode($delivered->payload);
        self::assertIsArray($payload);
        /** @var array<string, mixed> $payload */
        $redelivery = new RawGatewayEvent(
            $this->card->provider(),
            $delivered->event_id,
            $delivered->type,
            $payload,
            Instants::now($this->resolve(ClockInterface::class)),
        );

        self::assertSame(WebhookOutcome::Duplicate, $this->resolve(WebhookIngestor::class)->ingest($redelivery));
        $this->settle();

        self::assertSame(['billing.payment.initiated', 'billing.payment.authorized', 'billing.payment.capture_requested', 'billing.payment.captured'], $this->eventsOn($payment));
        self::assertSame(7000, BillingOrder::query()->findOrFail($order->toString())->amount_allocated);
    }

    public function test_capturing_a_payment_with_no_authorization_is_refused(): void
    {
        $order = $this->placeOrder();
        $charged = $this->chargeCard($order, '125.00')->unwrap();

        foreach ([$charged, PaymentId::fromString('pay-missing')] as $payment) {
            $capture = $this->checkout()->capture($payment, Money::of('10.00', 'GBP'));
            self::assertTrue($capture->isErr());
            self::assertStringContainsString($payment->toString(), $capture->unwrapErr()->reason());
            self::assertTrue($capture->unwrapErr()->error()->isNone());

            self::assertTrue($this->checkout()->void($payment)->isErr());
        }

        self::assertSame([], $this->card->holds()->captures());
        self::assertSame([], $this->card->holds()->voids());
        $this->assertNotRecorded('billing.payment.capture_requested');
    }

    public function test_an_order_the_adapter_has_never_seen_is_refused_without_authorizing(): void
    {
        $result = $this->authorize(OrderId::fromString('ord-missing'), '100.00');

        self::assertTrue($result->isErr());
        self::assertSame([], $this->card->holds()->authorizations());
        $this->assertNotRecorded('billing.payment.initiated');
    }

    /**
     * Authorizes the amount, in a single-capture programme unless the hold is to survive a
     * partial capture, and settles.
     *
     * @return Result<PaymentId, CheckoutRefused>
     */
    private function authorize(OrderId $order, string $amount, bool $surviving = false): Result
    {
        $money = Money::of($amount, 'GBP');
        $result = $this->checkout()->authorize(
            $order,
            $money,
            $this->card->provider(),
            new ExternalRef($this->card->provider(), 'card', 'tok_visa'),
            $surviving ? AuthorizationTerms::survivingPartialCapture($money) : AuthorizationTerms::singleCapture($money),
        );

        $this->settle();

        return $result;
    }

    private function checkout(): AuthorizeCard
    {
        return $this->resolve(AuthorizeCard::class);
    }

    private function paymentRow(PaymentId $payment): BillingPayment
    {
        return BillingPayment::query()->findOrFail($payment->toString());
    }

    /**
     * The stored names of the payment's events, in the order they were recorded.
     *
     * @return list<string>
     */
    private function eventsOn(PaymentId $payment): array
    {
        $events = [];

        foreach (DB::table('billing_events')->orderBy('id')->pluck('payload') as $stored) {
            $decoded = Json\decode(is_string($stored) ? $stored : '');
            self::assertIsArray($decoded);
            $headers = $decoded['headers'] ?? null;
            self::assertIsArray($headers);

            if (($headers[Header::AGGREGATE_ROOT_ID] ?? null) === $payment->toString()) {
                $name = $headers[Header::EVENT_TYPE] ?? null;
                self::assertIsString($name);
                $events[] = $name;
            }
        }

        return $events;
    }
}
