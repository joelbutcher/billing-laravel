<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Testing;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Laravel\Gateways\WebhookOutcome;
use JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd\EndToEndTestCase;
use JoelButcher\Billing\Laravel\Tests\Feature\Testing\Shapes\ShapedCardProvider;
use Psl\Json;
use Psl\Vec;

/**
 * A simulated provider extends a fake and overrides payload(), and envelope() where its event id
 * and type sit elsewhere: every webhook the fake sends then reaches the translator in that shape.
 */
final class SimulatedShapesTest extends EndToEndTestCase
{
    public function test_a_card_provider_s_own_envelope_and_payload_reach_its_translator(): void
    {
        $this->card = ShapedCardProvider::register($this->application());
        $order = $this->placeOrder();

        $failed = $this->chargeCard($order, '125.00')->unwrap();
        self::assertSame(WebhookOutcome::Processed, $this->card->fail($failed, 'insufficient_funds'));
        $this->settle();
        $this->payByCard($order, '125.00');

        $this->assertRecorded('billing.payment.failed', static fn (object $event): bool => $event instanceof PaymentFailed
            && $event->error->code === 'insufficient_funds');
        $this->assertRecorded('billing.order.marked_paid');

        [$failure, $success] = $this->webhookBodies();
        self::assertSame('card.charge.failed', $failure['event'] ?? null);
        self::assertSame(['ref', 'amount', 'currency', 'reason'], array_keys(is_array($failure['subject'] ?? null) ? $failure['subject'] : []));
        self::assertSame('card.charge.succeeded', $success['event'] ?? null);
        self::assertArrayNotHasKey('id', $success);
        self::assertArrayNotHasKey('type', $success);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function webhookBodies(): array
    {
        return Vec\map(
            DB::table('billing_webhooks')->orderBy('id')->pluck('payload')->all(),
            static function (mixed $payload): array {
                $body = Json\decode(is_string($payload) ? $payload : '');

                return is_array($body) ? $body : [];
            },
        );
    }
}
