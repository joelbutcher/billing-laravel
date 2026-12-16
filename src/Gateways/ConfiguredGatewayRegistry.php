<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use Illuminate\Contracts\Container\Container;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayEventTranslator;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayRegistry;
use JoelButcher\Billing\Contracts\Ports\Gateway\PaymentGateway;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\Exceptions\GatewayNotConfigured;
use JoelButcher\Billing\Laravel\Exceptions\MisconfiguredGateway;

/**
 * The gateways and webhook handling configured in `billing.gateways`.
 *
 * One entry per provider name:
 *
 * ```php
 * 'acme' => [
 *     'capabilities' => [SupportsInstantCharge::class => AcmeInstantCharge::class],
 *     'translator' => AcmeEventTranslator::class,          // turns its webhooks into commands
 *     'verifier' => HmacWebhookSignature::class,           // a VerifiesWebhookSignature
 *     'signing' => ['secret' => env('ACME_WEBHOOK_SECRET')],
 *     'reader' => AcmeWebhookReader::class,                // optional: ReadsWebhookEvents
 * ],
 * ```
 *
 * Webhooks fail closed: a provider with no `verifier` has every webhook refused. Only a simulated
 * provider may skip verification, with `'verifier' => false`, and the service provider refuses to
 * boot with that in production.
 *
 * Adapters are resolved from the container when first asked for, so they can take their own
 * dependencies. The provider checks every entry on boot, so an adapter listed under a capability
 * it does not implement fails the deploy rather than the first checkout.
 *
 * Never branch on a provider's name: if a flow needs to know what a provider can do, ask for the
 * capability.
 */
final readonly class ConfiguredGatewayRegistry implements GatewayRegistry
{
    /**
     * @param  array<mixed>  $gateways  the `billing.gateways` config
     */
    public function __construct(
        private Container $container,
        private array $gateways,
    ) {}

    /**
     * @template T of PaymentGateway
     *
     * @param  class-string<T>  $capability
     * @return T
     *
     * @throws GatewayNotConfigured when the provider has no adapter for the capability
     * @throws MisconfiguredGateway when the adapter is not what it is configured as
     */
    public function forCapability(string $capability, Provider $provider): PaymentGateway
    {
        $gateway = $this->adapter($capability, $provider);

        return $this->answeringFor($gateway, $gateway->provider(), $provider);
    }

    /**
     * Whether the provider has an entry at all. Webhooks for any other provider are not found.
     */
    public function isConfigured(Provider $provider): bool
    {
        return is_array($this->gateways[$provider->toString()] ?? null);
    }

    /**
     * @throws GatewayNotConfigured when the provider has no translator
     * @throws MisconfiguredGateway when the translator is not a GatewayEventTranslator
     */
    public function translator(Provider $provider): GatewayEventTranslator
    {
        $class = $this->entry($provider)['translator'] ?? null;

        if ($class === null) {
            throw GatewayNotConfigured::translator($provider);
        }

        return $this->make($provider, 'translator', $class, GatewayEventTranslator::class);
    }

    /**
     * What checks the provider's webhooks: its configured verifier, built with the provider passed
     * as `$provider`; UnverifiedWebhooks when it is configured as `false`; and otherwise
     * MissingWebhookVerifier, which refuses every request.
     *
     * @throws MisconfiguredGateway when the verifier is not a VerifiesWebhookSignature
     */
    public function verifier(Provider $provider): VerifiesWebhookSignature
    {
        $class = $this->entry($provider)['verifier'] ?? null;

        return match ($class) {
            null => new MissingWebhookVerifier,
            false => new UnverifiedWebhooks,
            default => $this->make($provider, 'verifier', $class, VerifiesWebhookSignature::class, ['provider' => $provider]),
        };
    }

    /**
     * The providers configured with `'verifier' => false`, whose webhooks are not verified.
     *
     * @return list<string>
     */
    public function unverifiedProviders(): array
    {
        $unverified = [];

        foreach ($this->gateways as $provider => $entry) {
            if (is_array($entry) && ($entry['verifier'] ?? null) === false) {
                $unverified[] = (string) $provider;
            }
        }

        return $unverified;
    }

    /**
     * The provider's webhook reader, or the JSON reader when none is configured.
     */
    public function reader(Provider $provider): ReadsWebhookEvents
    {
        $class = $this->entry($provider)['reader'] ?? JsonWebhookReader::class;

        return $this->make($provider, 'reader', $class, ReadsWebhookEvents::class);
    }

    /**
     * Checks every configured class against what it is configured as, without building any.
     *
     * @throws MisconfiguredGateway naming the first entry that is wrong
     */
    public function assertWellFormed(): void
    {
        foreach ($this->gateways as $provider => $entry) {
            $name = (string) $provider;

            if (! is_array($entry) || ! is_array($entry['capabilities'] ?? [])) {
                throw MisconfiguredGateway::malformed($name);
            }

            /** @var array<mixed> $capabilities */
            $capabilities = $entry['capabilities'] ?? [];

            foreach ($capabilities as $capability => $class) {
                if (! is_string($capability) || ! is_a($capability, PaymentGateway::class, true)) {
                    throw MisconfiguredGateway::unknownCapability($name, $capability);
                }

                self::assertIs($name, 'adapter', $class, $capability);
            }

            foreach (['translator' => GatewayEventTranslator::class, 'reader' => ReadsWebhookEvents::class] as $role => $expected) {
                if (isset($entry[$role])) {
                    self::assertIs($name, $role, $entry[$role], $expected);
                }
            }

            $verifier = $entry['verifier'] ?? null;

            if ($verifier !== null && $verifier !== false) {
                self::assertIs($name, 'verifier', $verifier, VerifiesWebhookSignature::class);
            }

            if (is_string($verifier) && is_a($verifier, HmacWebhookSignature::class, true)) {
                HmacWebhookSignature::settings($name, is_array($entry['signing'] ?? null) ? $entry['signing'] : []);
            }
        }
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $capability
     * @return T
     */
    private function adapter(string $capability, Provider $provider): object
    {
        $capabilities = $this->entry($provider)['capabilities'] ?? [];
        $class = is_array($capabilities) ? ($capabilities[$capability] ?? null) : null;

        if ($class === null) {
            throw GatewayNotConfigured::capability($capability, $provider);
        }

        if (! is_string($class) || ! is_a($class, $capability, true)) {
            throw MisconfiguredGateway::notA($provider->toString(), 'adapter', $class, $capability);
        }

        return $this->make($provider, 'adapter', $class, $capability);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $expected
     * @param  array<string, mixed>  $parameters
     * @return T
     */
    private function make(Provider $provider, string $role, mixed $class, string $expected, array $parameters = []): object
    {
        if (! is_string($class) || ! is_a($class, $expected, true)) {
            throw MisconfiguredGateway::notA($provider->toString(), $role, $class, $expected);
        }

        $instance = $this->container->make($class, $parameters);

        return $instance instanceof $expected
            ? $instance
            : throw MisconfiguredGateway::notA($provider->toString(), $role, get_debug_type($instance), $expected);
    }

    /**
     * @template T of object
     *
     * @param  T  $adapter
     * @return T
     */
    private function answeringFor(object $adapter, Provider $actual, Provider $configured): object
    {
        return $actual->equals($configured)
            ? $adapter
            : throw MisconfiguredGateway::answersFor($configured->toString(), $adapter::class, $actual->toString());
    }

    /**
     * @return array<mixed>
     */
    private function entry(Provider $provider): array
    {
        $entry = $this->gateways[$provider->toString()] ?? [];

        return is_array($entry) ? $entry : throw MisconfiguredGateway::malformed($provider->toString());
    }

    private static function assertIs(string $provider, string $role, mixed $class, string $expected): void
    {
        if (! is_string($class) || ! is_a($class, $expected, true)) {
            throw MisconfiguredGateway::notA($provider, $role, $class, $expected);
        }
    }
}
