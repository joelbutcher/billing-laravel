<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Testing;

use Brick\Money\Money;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\CollectionRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayEventTranslator;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsMandates;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use JoelButcher\Billing\Laravel\Exceptions\UnknownGatewayReference;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\Models\BillingPayment;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeMandateGateway;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * A direct-debit provider for tests and simulations, backed by the core's FakeMandateGateway.
 *
 * register() configures it as a provider with mandates, so CollectByMandate collects through it.
 * setUpMandate() stands in for the customer completing the provider's mandate set-up. Every
 * collection is acknowledged as submitted to the scheme, with a reference of the form
 * `collection_{ulid}`, unless refuseNext() says otherwise, and nothing is collected until the test
 * says what the scheme reports:
 *
 * ```php
 * $bank = FakeMandateProvider::register($this->app);
 *
 * $mandate = $bank->setUpMandate('cus-1');
 * $payment = $collectByMandate->collect($order, $amount, $bank->provider(), $mandate)->unwrap();
 * $bank->confirm($payment);                  // or $bank->fail($payment, 'refer_to_payer')
 *
 * $bank->indemnityClaim($payment);           // the customer claims the money back from their bank
 * $bank->resolveDispute($payment, won: true);
 * ```
 *
 * Its webhooks have the shape `{id, type, reference, amount, currency, reason?, outcome?}`, with the
 * amount in minor units and `reference` naming the collection, and go through the WebhookIngestor
 * exactly as a real provider's would. A simulated provider can extend it and override payload(),
 * envelope() and translator() to speak its own shape.
 *
 * It keeps nothing a later request needs: mandate and collection references and webhook ids are
 * unique across instances, and every report finds the collection from the stored reference. So one
 * request can collect and a later one, with a new instance, report the outcome. In multi-tenant
 * mode, report each outcome inside the tenant that took the payment: payment ids may repeat across
 * tenants.
 */
class FakeMandateProvider implements SupportsMandates
{
    use SendsFakeWebhooks;

    private readonly FakeMandateGateway $gateway;

    /** @var array<string, string> */
    private array $mandates = [];

    /** @var Option<GatewayError> */
    private Option $refusal;

    final public function __construct(
        private readonly Provider $provider,
        private readonly Container $app,
    ) {
        $this->gateway = new FakeMandateGateway($provider, $app->make(ClockInterface::class));
        $this->refusal = None();
    }

    /**
     * Configures the provider under `billing.gateways.{name}` and binds this instance, so
     * the gateway registry hands it to CollectByMandate. Its webhooks are signed with
     * HmacWebhookSignature, under the configured `signing.secret` when there is one and a random
     * secret otherwise.
     *
     * @param  non-empty-string  $name
     */
    public static function register(Container $app, string $name = 'fake_mandate'): static
    {
        $fake = new static(Provider::fromString($name), $app);

        $app->instance(static::class, $fake);
        $app->make('config')->set("billing.gateways.{$name}", [
            'capabilities' => [
                SupportsMandates::class => static::class,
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
     * The core's fake behind this provider, which records every collection request it was sent.
     */
    public function gateway(): FakeMandateGateway
    {
        return $this->gateway;
    }

    /**
     * The customer sets up a mandate with the provider, which answers with its reference for it,
     * of the form `mandate_{ulid}`. Pass the reference to CollectByMandate.
     */
    public function setUpMandate(string $customer): ExternalRef
    {
        $mandate = new ExternalRef($this->provider, 'mandate', 'mandate_'.Str::ulid());
        $this->mandates[$mandate->id] = $customer;

        return $mandate;
    }

    /**
     * The mandates this instance set up, keyed by reference, each with the customer it is for.
     *
     * @return array<string, string>
     */
    public function mandates(): array
    {
        return $this->mandates;
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function collect(CollectionRequest $request): Result
    {
        $refusal = $this->refusal;
        $this->refusal = None();

        $refusal->mapOrElse(
            fn () => $this->gateway->willAck(),
            fn (GatewayError $error) => $this->gateway->willDecline($error),
        );

        return $this->gateway->collect($request)->map(fn (GatewayAck $ack): GatewayAck => new GatewayAck(
            new ExternalRef($this->provider, $ack->ref->type, $ack->ref->type.'_'.Str::ulid()),
            $ack->acknowledgedAt,
        ));
    }

    /**
     * Refuses the next collection with the error, as a provider rejecting it at submission, such
     * as for a cancelled mandate. Later collections are acknowledged again.
     */
    public function refuseNext(GatewayError $error): void
    {
        $this->refusal = Some($error);
    }

    /**
     * The scheme confirms the collection, for the payment's full amount. In multi-tenant mode,
     * call it inside the tenant that took the payment.
     *
     * @throws UnknownGatewayReference when no collection of this provider was submitted for the
     *                                 payment, or the payment is not projected yet
     */
    public function confirm(PaymentId $payment): WebhookOutcome
    {
        return $this->report($payment, 'collection.confirmed');
    }

    /**
     * The scheme fails the collection after it was submitted.
     *
     * @param  non-empty-string  $reason  the scheme's code, such as `refer_to_payer`
     *
     * @throws UnknownGatewayReference when no collection of this provider was submitted for the
     *                                 payment, or the payment is not projected yet
     */
    public function fail(PaymentId $payment, string $reason): WebhookOutcome
    {
        return $this->report($payment, 'collection.failed', ['reason' => $reason]);
    }

    /**
     * The customer claims the confirmed collection back from their bank under the Direct Debit
     * Guarantee, for its full amount. The money is taken back at once, and resolveDispute() says
     * whether it returns.
     *
     * @throws UnknownGatewayReference when no collection of this provider was submitted for the
     *                                 payment, or the payment is not projected yet
     */
    public function indemnityClaim(PaymentId $payment): WebhookOutcome
    {
        return $this->report($payment, 'collection.disputed');
    }

    /**
     * The claim is decided: won returns the money to the merchant, and lost leaves it with the
     * customer.
     *
     * @throws UnknownGatewayReference when no collection of this provider was submitted for the
     *                                 payment, or the payment is not projected yet
     */
    public function resolveDispute(PaymentId $payment, bool $won): WebhookOutcome
    {
        return $this->report($payment, 'dispute.resolved', [
            'outcome' => ($won ? DisputeOutcome::Won : DisputeOutcome::Lost)->value,
        ]);
    }

    /**
     * The webhook body for an outcome of the collection, less the envelope() that names its event
     * id and type. Every outcome is built here, so a simulated provider overrides this one method
     * to give each its own shape.
     *
     * @param  non-empty-string  $type  `collection.confirmed`, `collection.failed`,
     *                                  `collection.disputed` or `dispute.resolved`
     * @param  ExternalRef  $reference  the collection's reference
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
     * @param  non-empty-string  $type
     * @param  array<string, mixed>  $fields
     *
     * @throws UnknownGatewayReference
     * @throws MissingTenantContext in multi-tenant mode outside any tenant
     */
    private function report(PaymentId $payment, string $type, array $fields = []): WebhookOutcome
    {
        [$reference, $amount] = $this->collectionFor($payment);

        return $this->sendWebhook($type, $this->payload($type, $reference, $amount, $fields));
    }

    /**
     * The collection's reference and the amount it was for. A payment is collected for its own
     * amount, so the payment's read model gives the amount whichever instance submitted the
     * collection. Both are looked up in the current tenant, since payment ids may repeat across
     * tenants.
     *
     * @return array{ExternalRef, Money}
     *
     * @throws UnknownGatewayReference
     * @throws MissingTenantContext in multi-tenant mode outside any tenant
     */
    private function collectionFor(PaymentId $payment): array
    {
        $tenant = $this->currentTenant();

        return $this->app->make(GatewayReferences::class)
            ->referenceOf($payment, $this->provider, 'collection', $tenant)
            ->andThen(static function (ExternalRef $reference) use ($tenant, $payment): Option {
                $row = BillingPayment::query()
                    ->withoutGlobalScope('billing-tenant')
                    ->where('tenant_id', $tenant->toString())
                    ->find($payment->toString());

                return $row instanceof BillingPayment ? Some([$reference, $row->amountMoney()]) : None();
            })
            ->unwrapOrElse(static fn () => throw UnknownGatewayReference::forStream($payment->toString()));
    }
}
