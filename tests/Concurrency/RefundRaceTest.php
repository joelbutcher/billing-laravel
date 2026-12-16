<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Concurrency;

use Brick\Money\Money;
use Illuminate\Support\Facades\Bus;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;
use JoelButcher\Billing\Laravel\Gateways\Checkout\CheckoutRefused;
use JoelButcher\Billing\Laravel\Gateways\Checkout\RefundPayment;
use JoelButcher\Billing\Laravel\Projections\Models\BillingRefund;
use JoelButcher\Billing\Laravel\Testing\FakeCardProvider;
use JoelButcher\Billing\Laravel\Testing\InteractsWithBilling;
use JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd\ChecksOut;

final class RefundRaceTest extends ConcurrencyTestCase
{
    use ChecksOut;
    use InteractsWithBilling;

    protected FakeCardProvider $card;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([RelayMessages::class, ApplyEffects::class]);

        $this->card = FakeCardProvider::register($this->application());
    }

    public function test_one_of_four_racing_refunds_of_more_than_half_the_payment_goes_ahead(): void
    {
        $payment = $this->payByCard($this->placeOrder(), '100.00');

        $results = $this->race(4, fn (): string => $this->resolve(RefundPayment::class)
            ->refund($payment, Money::of('60.00', 'GBP'), RefundReason::CustomerRequest)
            ->match(
                err: static fn (CheckoutRefused $refused): string => $refused->reason(),
                ok: static fn (RefundId $refund): string => 'refunded',
            ));

        self::assertCount(4, $results);
        self::assertSame(1, count(array_filter($results, static fn (mixed $r): bool => $r === 'refunded')));
        self::assertSame(3, count(array_filter($results, static fn (mixed $r): bool => $r === 'This payment has GBP 40.00 left to refund.')));

        $row = BillingRefund::query()->sole();
        self::assertSame(RefundState::Requested->value, $row->state);
        self::assertTrue(BillingRefund::refundedSoFar(TenantId::single(), $payment)->isEqualTo(Money::of('60.00', 'GBP')));
    }
}
