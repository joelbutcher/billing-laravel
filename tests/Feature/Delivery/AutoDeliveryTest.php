<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use Brick\Money\Currency;
use Brick\Money\Money;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\Ordering\Command\AddOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Command\PlaceOrder;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;
use JoelButcher\Billing\Laravel\Tests\TestCase;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Option\None;

/**
 * Nothing faked: on a sync queue in auto mode, each dispatch relays, runs the sagas and applies
 * what they decide before it returns.
 */
final class AutoDeliveryTest extends TestCase
{
    public function test_a_placement_flows_through_to_its_payment_deadline_unaided(): void
    {
        $order = OrderId::fromString('ord-1');
        $bus = $this->resolve(CommandBus::class);
        $commands = [
            new DraftOrder($order, CustomerId::fromString('cus-1'), OrderOrigin::Checkout, Currency::of('GBP')),
            new AddOrderLine(new OrderLine(LineId::fromString('line-1'), new None, 'Annual plan', 1, Money::of('100.00', 'GBP'), [], [], Money::of('100.00', 'GBP'))),
            new PlaceOrder(Instants::now($this->resolve(ClockInterface::class))),
        ];

        $started = hrtime(true);
        $this->resolve(CorrelationContext::class)->within(CorrelationId::fromString('corr-1'), static function () use ($bus, $order, $commands): void {
            foreach ($commands as $command) {
                $bus->dispatch(AddressedCommand::of($order, $command));
            }
        });

        // A relay queued from inside a running relay leaves the work to it, never waiting on the
        // lock its own process holds: a wait would take seconds, the whole flow takes far less.
        self::assertLessThan(RelayMessages::WAIT_SECONDS / 5, (hrtime(true) - $started) / 1e9);

        self::assertSame(0, DB::table('billing_message_outbox')->where('consumed', false)->count());
        self::assertSame(0, DB::table('billing_process_effects')->whereNull('applied_at')->count());
        self::assertSame(1, DB::table('billing_deadlines')->count());
        self::assertSame(1, DB::table('billing_events')->where('payload', 'like', '%billing.order.payment_deadline_set%')->count());
    }

    public function test_a_drain_queued_while_another_runs_is_kept(): void
    {
        // The lock is released when the queued drain starts, not when it finishes, so an effect
        // committed during a drain's last pass still gets a drain of its own.
        self::assertInstanceOf(ShouldBeUniqueUntilProcessing::class, new ApplyEffects);
    }
}
