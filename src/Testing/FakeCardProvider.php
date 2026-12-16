<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Testing;

use Brick\Money\Money;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\AuthorizeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\ChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayEventTranslator;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsAuthorizeCapture;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsInstantCharge;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsRefunds;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use JoelButcher\Billing\Laravel\Exceptions\UnknownGatewayReference;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\Models\BillingPayment;
use JoelButcher\Billing\Laravel\Projections\Models\BillingRefund;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeAuthorizeCaptureGateway;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeInstantChargeGateway;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeRefundGateway;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * A card provider for tests and simulations, backed by the core's FakeInstantChargeGateway,
 * FakeAuthorizeCaptureGateway and FakeRefundGateway.
 *
 * register() configures it as a provider with instant charge, with authorize and capture, and with
 * refunds, so ChargeCard, AuthorizeCard and RefundPayment work through it. Every instruction is
 * acknowledged with a reference of the form `{type}_{ulid}`, such as `charge_…`,
 * `authorization_…` or `refund_…`, and nothing is captured or paid back until the test says what
 * the provider reports:
 *
 * ```php
 * $card = FakeCardProvider::register($this->app);
 *
 * $payment = $chargeCard->charge($order, $amount, $card->provider(), $token)->unwrap();
 * $card->succeed($payment);                  // or $card->fail($payment, 'insufficient_funds')
 *
 * $held = $authorizeCard->authorize($order, $amount, $card->provider(), $token, $terms)->unwrap();
 * $authorizeCard->capture($held, $amount);
 * $card->captured($held, $amount);
 *
 * $card->chargeBack($payment);              // the cardholder disputes the charge
 * $card->resolveDispute($payment, won: false);
 *
 * $refund = $refundPayment->refund($payment, $amount, RefundReason::CustomerRequest)->unwrap();
 * $card->refundSucceeded($refund);          // or $card->refundFailed($refund, 'charge_too_old')
 * ```
 *
 * Its webhooks have the shape `{id, type, reference, amount, currency, reason?, outcome?}`, with the amount
 * in minor units, and go through the WebhookIngestor exactly as a real provider's would. A
 * charge's webhooks, and its dispute's, name the charge reference, a capture's the authorization it drew on, and a
 * refund's the refund reference. A
 * simulated provider can extend it and override payload(), envelope() and translator() to speak
 * its own shape.
 *
 * It keeps nothing a later request needs: references and webhook ids are unique across instances,
 * and succeed(), fail(), chargeBack(), resolveDispute(), captured(), refundSucceeded() and
 * refundFailed() find the charge,
 * authorization or refund from the stored reference.
 * So one request can charge and a later one, with a new instance, report the outcome. In
 * multi-tenant mode, report each outcome inside the tenant that took the payment: payment ids may
 * repeat across tenants.
 */
class FakeCardProvider implements SupportsAuthorizeCapture, SupportsInstantCharge, SupportsRefunds
{
    use SendsFakeWebhooks;

    private readonly FakeInstantChargeGateway $gateway;

    private readonly FakeAuthorizeCaptureGateway $holds;

    private readonly FakeRefundGateway $refunds;

    /** @var Option<GatewayError> */
    private Option $refusal;

    /** @var Option<GatewayError> */
    private Option $authorizationRefusal;

    /** @var Option<GatewayError> */
    private Option $captureRefusal;

    /** @var Option<GatewayError> */
    private Option $voidRefusal;

    /** @var Option<GatewayError> */
    private Option $refundRefusal;

    final public function __construct(
        private readonly Provider $provider,
        private readonly Container $app,
    ) {
        $this->gateway = new FakeInstantChargeGateway($provider, $app->make(ClockInterface::class));
        $this->holds = new FakeAuthorizeCaptureGateway($provider, $app->make(ClockInterface::class));
        $this->refunds = new FakeRefundGateway($provider, $app->make(ClockInterface::class));
        $this->refusal = None();
        $this->authorizationRefusal = None();
        $this->captureRefusal = None();
        $this->voidRefusal = None();
        $this->refundRefusal = None();
    }

    /**
     * Configures the provider under `billing.gateways.{name}` and binds this instance, so
     * the gateway registry hands it to ChargeCard, AuthorizeCard and RefundPayment. Its webhooks are signed with
     * HmacWebhookSignature, under the configured `signing.secret` when there is one and a random
     * secret otherwise.
     *
     * @param  non-empty-string  $name
     */
    public static function register(Container $app, string $name = 'fake_card'): static
    {
        $fake = new static(Provider::fromString($name), $app);

        $app->instance(static::class, $fake);
        $app->make('config')->set("billing.gateways.{$name}", [
            'capabilities' => [
                SupportsInstantCharge::class => static::class,
                SupportsAuthorizeCapture::class => static::class,
                SupportsRefunds::class => static::class,
            ],
            'translator' => static::translator(),
            ...self::signing($app, $name),
        ]);

        return $fake;
    }

    public function provider(): Provider
    {
        return $this->provider;
    }

    /**
     * The core's fake behind this provider, which records every charge request it was sent.
     */
    public function gateway(): FakeInstantChargeGateway
    {
        return $this->gateway;
    }

    /**
     * The core's fake behind this provider's holds, which records every authorization, capture and
     * void it was sent.
     */
    public function holds(): FakeAuthorizeCaptureGateway
    {
        return $this->holds;
    }

    /**
     * The core's fake behind this provider's refunds, which records every refund it was sent.
     */
    public function refunds(): FakeRefundGateway
    {
        return $this->refunds;
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function charge(ChargeRequest $request): Result
    {
        $refusal = $this->refusal;
        $this->refusal = None();

        $refusal->mapOrElse(
            fn () => $this->gateway->willAck(),
            fn (GatewayError $error) => $this->gateway->willDecline($error),
        );

        return $this->unique($this->gateway->charge($request));
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function authorize(AuthorizeRequest $request): Result
    {
        $refusal = $this->authorizationRefusal;
        $this->authorizationRefusal = None();

        $refusal->mapOrElse(
            fn () => $this->holds->willAck(),
            fn (GatewayError $error) => $this->holds->willDecline($error),
        );

        return $this->unique($this->holds->authorize($request));
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function capture(ExternalRef $authorization, Money $amount): Result
    {
        $refusal = $this->captureRefusal;
        $this->captureRefusal = None();

        $refusal->mapOrElse(
            fn () => $this->holds->willAck(),
            fn (GatewayError $error) => $this->holds->willDecline($error),
        );

        return $this->unique($this->holds->capture($authorization, $amount));
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function void(ExternalRef $authorization): Result
    {
        $refusal = $this->voidRefusal;
        $this->voidRefusal = None();

        $refusal->mapOrElse(
            fn () => $this->holds->willAck(),
            fn (GatewayError $error) => $this->holds->willDecline($error),
        );

        return $this->unique($this->holds->void($authorization));
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function refund(ExternalRef $charge, Money $amount, RefundReason $reason): Result
    {
        $refusal = $this->refundRefusal;
        $this->refundRefusal = None();

        $refusal->mapOrElse(
            fn () => $this->refunds->willAck(),
            fn (GatewayError $error) => $this->refunds->willDecline($error),
        );

        return $this->unique($this->refunds->refund($charge, $amount, $reason));
    }

    /**
     * Refuses the next charge with the error, as a provider declining the card at once. Later
     * charges are acknowledged again.
     */
    public function refuseNext(GatewayError $error): void
    {
        $this->refusal = Some($error);
    }

    /**
     * Refuses the next authorization with the error, as a provider declining the hold at once.
     * Later authorizations are acknowledged again.
     */
    public function refuseNextAuthorization(GatewayError $error): void
    {
        $this->authorizationRefusal = Some($error);
    }

    /**
     * Refuses the next capture with the error, as a provider declining to draw on the hold at
     * once. Later captures are acknowledged again.
     */
    public function refuseNextCapture(GatewayError $error): void
    {
        $this->captureRefusal = Some($error);
    }

    /**
     * Refuses the next void with the error, as a provider declining to release the hold at once.
     * Later voids are acknowledged again.
     */
    public function refuseNextVoid(GatewayError $error): void
    {
        $this->voidRefusal = Some($error);
    }

    /**
     * Refuses the next refund with the error, as a provider declining the instruction at once.
     * Later refunds are acknowledged again.
     */
    public function refuseNextRefund(GatewayError $error): void
    {
        $this->refundRefusal = Some($error);
    }

    /**
     * Reports that the payment's charge succeeded, for its full amount. In multi-tenant mode, call
     * it inside the tenant that took the payment.
     *
     * @throws UnknownGatewayReference when no charge of this provider was acknowledged for the
     *                                 payment, or the payment is not projected yet
     */
    public function succeed(PaymentId $payment): WebhookOutcome
    {
        [$reference, $amount] = $this->chargeFor($payment);

        return $this->sendWebhook('charge.succeeded', $this->payload('charge.succeeded', $reference, $amount, []));
    }

    /**
     * Reports that the payment's charge failed after it was acknowledged.
     *
     * @param  non-empty-string  $reason  the provider's code, such as `insufficient_funds`
     *
     * @throws UnknownGatewayReference when no charge of this provider was acknowledged for the
     *                                 payment, or the payment is not projected yet
     */
    public function fail(PaymentId $payment, string $reason): WebhookOutcome
    {
        [$reference, $amount] = $this->chargeFor($payment);

        return $this->sendWebhook('charge.failed', $this->payload('charge.failed', $reference, $amount, ['reason' => $reason]));
    }

    /**
     * Reports that the cardholder disputed the payment's charge with their bank, for its full
     * amount: a chargeback. The money is taken back at once, and resolveDispute() says whether it
     * returns. Only an instant charge can be charged back here.
     *
     * @throws UnknownGatewayReference when no charge of this provider was acknowledged for the
     *                                 payment, or the payment is not projected yet
     */
    public function chargeBack(PaymentId $payment): WebhookOutcome
    {
        [$reference, $amount] = $this->chargeFor($payment);

        return $this->sendWebhook('charge.disputed', $this->payload('charge.disputed', $reference, $amount, []));
    }

    /**
     * Reports how the charge's dispute was decided: won returns the money to the merchant, and
     * lost leaves it with the cardholder.
     *
     * @throws UnknownGatewayReference when no charge of this provider was acknowledged for the
     *                                 payment, or the payment is not projected yet
     */
    public function resolveDispute(PaymentId $payment, bool $won): WebhookOutcome
    {
        [$reference, $amount] = $this->chargeFor($payment);

        return $this->sendWebhook('charge.dispute_resolved', $this->payload('charge.dispute_resolved', $reference, $amount, [
            'outcome' => ($won ? DisputeOutcome::Won : DisputeOutcome::Lost)->value,
        ]));
    }

    /**
     * Reports that the provider captured the amount from the payment's authorization. In
     * multi-tenant mode, call it inside the tenant that authorized the payment.
     *
     * @throws UnknownGatewayReference when no authorization of this provider was acknowledged for
     *                                 the payment
     */
    public function captured(PaymentId $payment, Money $amount): WebhookOutcome
    {
        $authorization = $this->app->make(GatewayReferences::class)
            ->referenceOf($payment, $this->provider, 'authorization', $this->currentTenant())
            ->unwrapOrElse(static fn () => throw UnknownGatewayReference::forStream($payment->toString()));

        return $this->sendWebhook('charge.captured', $this->payload('charge.captured', $authorization, $amount, []));
    }

    /**
     * Reports that the provider paid the refund back. In multi-tenant mode, call it inside the
     * tenant that requested the refund.
     *
     * @throws UnknownGatewayReference when no refund of this provider was acknowledged for the
     *                                 refund id, or the refund is not projected yet
     */
    public function refundSucceeded(RefundId $refund): WebhookOutcome
    {
        [$reference, $amount] = $this->refundFor($refund);

        return $this->sendWebhook('refund.succeeded', $this->payload('refund.succeeded', $reference, $amount, []));
    }

    /**
     * Reports that the provider could not pay the refund back after accepting it.
     *
     * @param  non-empty-string  $reason  the provider's code, such as `charge_too_old`
     *
     * @throws UnknownGatewayReference when no refund of this provider was acknowledged for the
     *                                 refund id, or the refund is not projected yet
     */
    public function refundFailed(RefundId $refund, string $reason): WebhookOutcome
    {
        [$reference, $amount] = $this->refundFor($refund);

        return $this->sendWebhook('refund.failed', $this->payload('refund.failed', $reference, $amount, ['reason' => $reason]));
    }

    /**
     * Reports that a refund the provider had paid came back, as one sent to a closed card account does.
     *
     * @param  non-empty-string  $reason  the provider's code, such as `account_closed`
     *
     * @throws UnknownGatewayReference when no refund of this provider was acknowledged for the
     *                                 refund id, or the refund is not projected yet
     */
    public function refundReversed(RefundId $refund, string $reason): WebhookOutcome
    {
        [$reference, $amount] = $this->refundFor($refund);

        return $this->sendWebhook('refund.reversed', $this->payload('refund.reversed', $reference, $amount, ['reason' => $reason]));
    }

    /**
     * The webhook body for an outcome of the charge, less the envelope() that names its event id
     * and type. Every outcome is built here, so a simulated provider overrides this one method to
     * give each its own shape.
     *
     * @param  non-empty-string  $type  `charge.succeeded`, `charge.failed`, `charge.disputed`,
     *                                  `charge.dispute_resolved`, `charge.captured`,
     *                                  `refund.succeeded` or `refund.failed`
     * @param  array<string, mixed>  $fields  what the outcome adds: `reason` for a failure, and
     *                                        `outcome`, `won` or `lost`, for a resolved dispute
     * @return array<string, mixed>
     */
    protected function payload(string $type, ExternalRef $reference, Money $amount, array $fields): array
    {
        return [
            'reference' => $reference->id,
            'amount' => $amount->getMinorAmount()->toInt(),
            'currency' => $amount->getCurrency()->getCurrencyCode(),
            ...$fields,
        ];
    }

    /**
     * @return class-string<GatewayEventTranslator>
     */
    protected static function translator(): string
    {
        return FakeEventTranslator::class;
    }

    protected function container(): Container
    {
        return $this->app;
    }

    /**
     * The ack with a reference no other instance has issued.
     *
     * @param  Result<GatewayAck, GatewayError>  $result
     * @return Result<GatewayAck, GatewayError>
     */
    private function unique(Result $result): Result
    {
        return $result->map(fn (GatewayAck $ack): GatewayAck => new GatewayAck(
            new ExternalRef($this->provider, $ack->ref->type, $ack->ref->type.'_'.Str::ulid()),
            $ack->acknowledgedAt,
        ));
    }

    /**
     * The charge's reference and the amount it was for. A payment is charged for its own amount,
     * so the payment's read model gives the amount whichever instance took the charge. Both are
     * looked up in the current tenant, since payment ids may repeat across tenants.
     *
     * @return array{ExternalRef, Money}
     *
     * @throws MissingTenantContext in multi-tenant mode outside any tenant
     */
    private function chargeFor(PaymentId $payment): array
    {
        $tenant = $this->currentTenant();

        return $this->app->make(GatewayReferences::class)
            ->referenceOf($payment, $this->provider, 'charge', $tenant)
            ->andThen(static function (ExternalRef $reference) use ($tenant, $payment): Option {
                $row = BillingPayment::query()
                    ->withoutGlobalScope('billing-tenant')
                    ->where('tenant_id', $tenant->toString())
                    ->find($payment->toString());

                return $row instanceof BillingPayment ? Some([$reference, $row->amountMoney()]) : None();
            })
            ->unwrapOrElse(static fn () => throw UnknownGatewayReference::forStream($payment->toString()));
    }

    /**
     * The refund's reference and its amount, from the refunds read model, both looked up in the
     * current tenant.
     *
     * @return array{ExternalRef, Money}
     *
     * @throws MissingTenantContext in multi-tenant mode outside any tenant
     */
    private function refundFor(RefundId $refund): array
    {
        $tenant = $this->currentTenant();

        return $this->app->make(GatewayReferences::class)
            ->referenceOf($refund, $this->provider, 'refund', $tenant)
            ->andThen(static function (ExternalRef $reference) use ($tenant, $refund): Option {
                $row = BillingRefund::query()
                    ->withoutGlobalScope('billing-tenant')
                    ->where('tenant_id', $tenant->toString())
                    ->find($refund->toString());

                return $row instanceof BillingRefund ? Some([$reference, $row->amountMoney()]) : None();
            })
            ->unwrapOrElse(static fn () => throw UnknownGatewayReference::forStream($refund->toString()));
    }
}
