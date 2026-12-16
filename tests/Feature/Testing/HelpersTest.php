<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Testing;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\MessageOutbox\OutboxRepository;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Laravel\BillingServiceProvider;
use JoelButcher\Billing\Laravel\Exceptions\BillingDidNotSettle;
use JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd\EndToEndTestCase;
use PHPUnit\Framework\AssertionFailedError;
use Psl\Vec;

final class HelpersTest extends EndToEndTestCase
{
    public function test_settle_names_the_loop_when_billing_never_settles(): void
    {
        $order = $this->placeOrder();

        // A consumer that hands every message back to the outbox never lets the relay rest.
        $outbox = $this->resolve(OutboxRepository::class);
        $this->application()->instance(RequeuingConsumer::class, new RequeuingConsumer($outbox));
        $this->application()->tag([RequeuingConsumer::class], BillingServiceProvider::REACTORS_TAG);
        $outbox->persist(...$this->messagesOn($order));

        try {
            $this->settle();
        } catch (BillingDidNotSettle $loop) {
            self::assertStringContainsString('50 rounds', $loop->getMessage());
            self::assertStringContainsString('billing.order.placed', $loop->getMessage());

            return;
        }

        self::fail('settle() returned although billing never came to rest.');
    }

    public function test_apply_next_effect_steps_through_one_tenant_s_effects(): void
    {
        $order = $this->placeOrder(settle: false);
        $this->relay();

        self::assertTrue($this->applyNextEffect(TenantId::fromString('another-tenant'))->isNone());

        $first = $this->applyNextEffect()->unwrap();
        $applied = [$first];

        while (($next = $this->applyNextEffect())->isSome()) {
            $applied[] = $next->unwrap();
        }

        self::assertGreaterThan(1, count($applied), 'Placing an order decides more than one effect.');
        self::assertSame($applied, Vec\sort($applied), 'Effects are applied in the order they were decided.');
        $this->assertEffectApplied(SetPaymentDeadline::class);
        $this->relay();
        $this->assertRecorded('billing.order.payment_deadline_set', static fn (object $event, string $stream): bool => $stream === $order->toString());
    }

    public function test_the_assertions_fail_when_billing_disagrees(): void
    {
        $this->placeOrder();

        $this->assertFails(fn () => $this->assertRecorded('billing.order.marked_paid'));
        $this->assertFails(fn () => $this->assertRecorded('billing.order.placed', static fn (): bool => false));
        $this->assertFails(fn () => $this->assertNotRecorded('billing.order.placed'));
        $this->assertFails(fn () => $this->assertEffectApplied(RequeuingConsumer::class));
        $this->assertFails(fn () => $this->assertNoOpenSagas());
    }

    public function test_a_paid_order_s_settlement_rests_until_the_order_is_completed(): void
    {
        $order = $this->placeOrder();
        $this->payByCard($order, '125.00');

        $this->assertNoOpenSagas();
        self::assertSame('paid', $this->settlementState($order)['phase'] ?? null);
        self::assertFalse($this->settlementIsComplete($order), 'A paid order\'s settlement follows it in case funding is reversed.');

        $this->completeOrder($order);

        self::assertTrue($this->settlementIsComplete($order));
        $this->assertNoOpenSagas();
    }

    public function test_a_paid_order_s_settlement_still_holding_money_is_open(): void
    {
        $order = $this->placeOrder();
        $this->payByCard($order, '125.00');

        // A balance draw the settlement made that its balance has yet to answer.
        $state = $this->settlementState($order);
        $state['offered'] = ['amount' => '10.00', 'currency' => 'GBP'];
        DB::table('billing_processes')
            ->where('process_type', 'order_settlement')
            ->where('scope', $order->toString())
            ->update(['state' => json_encode($state, JSON_THROW_ON_ERROR)]);

        $this->assertFails(fn () => $this->assertNoOpenSagas());
        $this->assertNoOpenSagas(except: ['order_settlement']);
    }

    public function test_the_billing_tenant_scopes_the_assertions(): void
    {
        $this->placeOrder();

        $this->withBillingTenant(TenantId::fromString('another-tenant'));

        $this->assertNotRecorded('billing.order.placed');
        $this->assertNoOpenSagas();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function settlementState(OrderId $order): array
    {
        $state = DB::table('billing_processes')
            ->where('process_type', 'order_settlement')
            ->where('scope', $order->toString())
            ->value('state');
        self::assertIsString($state);
        $decoded = json_decode($state, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function settlementIsComplete(OrderId $order): bool
    {
        return (bool) DB::table('billing_processes')
            ->where('process_type', 'order_settlement')
            ->where('scope', $order->toString())
            ->value('is_complete');
    }

    /**
     * @param  callable(): void  $assertion
     */
    private function assertFails(callable $assertion): void
    {
        try {
            $assertion();
        } catch (AssertionFailedError) {
            return;
        }

        self::fail('The assertion passed.');
    }

    /**
     * @return list<Message>
     */
    private function messagesOn(OrderId $order): array
    {
        $messages = [];

        foreach ($this->resolve(MessageRepository::class)->retrieveAll($order) as $message) {
            $messages[] = $message;
        }

        return $messages;
    }
}
