<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Brick\Money\Money;
use Illuminate\Contracts\Container\Container;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsRefunds;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Laravel\Testing\FakeMandateProvider;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeRefundGateway;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Result\Result;

/**
 * A direct-debit provider that also takes refunds of confirmed collections, acknowledging each
 * one and recording it.
 */
final class RefundingMandateProvider extends FakeMandateProvider implements SupportsRefunds
{
    private ?FakeRefundGateway $refunds = null;

    /**
     * @param  non-empty-string  $name
     */
    public static function register(Container $app, string $name = 'refunding_mandate'): static
    {
        $fake = parent::register($app, $name);

        $app->make('config')->set("billing.gateways.{$name}.capabilities.".SupportsRefunds::class, self::class);

        return $fake;
    }

    public function refunds(): FakeRefundGateway
    {
        return $this->refunds ??= new FakeRefundGateway($this->provider(), $this->container()->make(ClockInterface::class));
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function refund(ExternalRef $charge, Money $amount, RefundReason $reason): Result
    {
        return $this->refunds()->refund($charge, $amount, $reason);
    }
}
