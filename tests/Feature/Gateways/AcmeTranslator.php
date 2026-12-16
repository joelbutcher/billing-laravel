<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayEventTranslator;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\Command\CapturePayment;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;

/**
 * Turns Acme's `charge.succeeded` webhook into a capture of the payment its charge belongs to.
 */
final readonly class AcmeTranslator implements GatewayEventTranslator
{
    public function __construct(private GatewayReferences $references) {}

    public function translate(RawGatewayEvent $event): iterable
    {
        if ($event->type !== 'charge.succeeded') {
            return [];
        }

        $charge = $event->payload['charge_id'] ?? null;
        $amount = $event->payload['amount'] ?? null;
        $currency = $event->payload['currency'] ?? null;

        if (! is_string($charge) || $charge === '' || ! is_int($amount) || ! is_string($currency) || $currency === '') {
            return [];
        }

        $reference = new ExternalRef($event->provider, 'charge', $charge);

        return [AddressedCommand::of(
            PaymentId::fromString($this->references->resolve($reference)),
            new CapturePayment(Money::ofMinor($amount, $currency), $reference, $event->eventId, $event->receivedAt),
        )];
    }
}
