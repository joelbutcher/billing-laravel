<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Core\Financing\Command\RecordAdvanceClawback;
use JoelButcher\Billing\Laravel\Delivery\BillingMessageConsumer;
use JoelButcher\Billing\Laravel\Gateways\Checkout\RefundPayment;

/**
 * Probes at-least-once delivery: after real flows run to rest, every message ever relayed is
 * delivered to the whole consumer (projections, reactors, sagas) a second time. Saga state and the
 * effects they decide must not change.
 */
final class RedeliveryTest extends EndToEndTestCase
{
    public function test_redelivering_every_message_changes_no_saga_state_and_decides_no_new_effect(): void
    {
        // 1. pay, partially refund, complete
        $a = $this->placeOrder('ord-a');
        $paymentA = $this->payByCard($a, '125.00');
        $refund = $this->inBillingContext(fn () => $this->resolve(RefundPayment::class)->refund($paymentA, Money::of('20.00', 'GBP'), RefundReason::CustomerRequest))->unwrap();
        $this->settle();
        $this->card->refundSucceeded($refund);
        $this->settle();
        $e = $this->placeOrder('ord-e');
        $this->payByCard($e, '125.00');
        $this->completeOrder($e);

        // 2. pay, charged back, dispute lost, paid again
        $b = $this->placeOrder('ord-b');
        $first = $this->payByCard($b, '125.00');
        $this->card->chargeBack($first);
        $this->settle();
        $this->card->resolveDispute($first, won: false);
        $this->settle();
        $this->payByCard($b, '125.00');

        // 3. a lender pays out and claws it back, then paid by card
        $c = $this->placeOrder('ord-c');
        $advance = $this->fundAdvance('125.00', $c);
        $this->onAdvance($advance, new RecordAdvanceClawback($advance, TransactionId::fromString('txn-clawback-1'), Money::of('125.00', 'GBP'), self::lenderRef('clawback', 'claw_1'), $this->now()));
        $this->payByCard($c, '125.00');

        // 4. failed charge, left failed
        $d = $this->placeOrder('ord-d');
        $failed = $this->chargeCard($d, '125.00')->unwrap();
        $this->card->fail($failed, 'insufficient_funds');
        $this->settle();

        $before = $this->snapshot();
        self::assertGreaterThan(5, count($before['states']), 'precondition: the flows created saga state');

        $serializer = $this->resolve(MessageSerializer::class);
        $consumer = $this->resolve(BillingMessageConsumer::class);
        $replayed = 0;

        foreach (DB::table('billing_message_outbox')->orderBy('id')->get() as $row) {
            /** @var object{payload: string} $row */
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);

            $consumer->handle($serializer->unserializePayload($payload));
            $replayed++;
        }

        self::assertGreaterThan(50, $replayed, 'precondition: the flows relayed their messages');

        $after = $this->snapshot();

        self::assertSame($before['states'], $after['states'], 'Redelivery changed saga state or started a saga.');
        self::assertSame($before['effects'], $after['effects'], 'Redelivery decided new effects.');
    }

    /**
     * @return array{states: array<string, string>, effects: int}
     */
    private function snapshot(): array
    {
        $states = [];

        foreach (DB::table('billing_processes')->orderBy('process_key')->get() as $row) {
            /** @var object{process_key: string, state: string} $row */
            $states[$row->process_key] = $row->state;
        }

        return ['states' => $states, 'effects' => DB::table('billing_process_effects')->count()];
    }
}
