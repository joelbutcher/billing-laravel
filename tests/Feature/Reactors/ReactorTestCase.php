<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Reactors;

use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootId;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\CapturePayment;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerLine;
use JoelButcher\Billing\Laravel\Tests\Feature\Delivery\DeliveryTestCase;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;

/**
 * Drives whole flows through the command bus, the relay and the effect drain, so the reactors run
 * exactly as they do in an application.
 */
abstract class ReactorTestCase extends DeliveryTestCase
{
    protected function sendTo(AggregateRootId $target, object $command, string $tenant = 'tenant-1', string $correlation = 'corr-1'): void
    {
        $bus = $this->resolve(CommandBus::class);

        $this->as($tenant, $correlation, static fn () => $bus->dispatch(AddressedCommand::of($target, $command)));
    }

    /**
     * Relays and drains until nothing is left to do.
     */
    protected function settle(): void
    {
        for ($round = 0; $round < 20; $round++) {
            if ($this->relay() + $this->drain() === 0) {
                return;
            }
        }

        self::fail('The flow did not settle.');
    }

    /**
     * Places a £100.00 order and pays it in full by card through `acme`.
     */
    protected function paidOrder(string $order = 'ord-1', string $payment = 'pay-1'): PaymentId
    {
        $id = $this->draft($order);
        $this->place($id);
        $this->settle();

        return $this->pay($id, $payment, '100.00');
    }

    /**
     * @param  non-empty-string  $gatewayEventId
     */
    protected function pay(OrderId $order, string $payment, string $amount, string $gatewayEventId = 'evt_1'): PaymentId
    {
        $id = PaymentId::fromString($payment);
        $money = Money::of($amount, 'GBP');

        $this->sendTo($id, new InitiatePayment($id, MethodFamily::Instant, $money, Provider::fromString('acme'), new Some($order), new None));
        $this->settle();

        $this->sendTo($id, new CapturePayment(
            $money,
            new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_'.$payment),
            $gatewayEventId,
            Instants::now($this->resolve(ClockInterface::class)),
        ));
        $this->settle();

        return $id;
    }

    /**
     * Marks every relayed message pending again, as a relay that crashed before marking them
     * consumed would leave them.
     */
    protected function redeliverEverything(): void
    {
        DB::table('billing_message_outbox')->update(['consumed' => false]);
    }

    /**
     * Every posted ledger line, in posting order, as "Dr account 1.00".
     *
     * @return list<string>
     */
    protected function ledgerLines(): array
    {
        $lines = [];

        foreach (BillingLedgerLine::query()->orderBy('id')->get() as $line) {
            $side = $line->side === 'debit' ? 'Dr' : 'Cr';
            $lines[] = "{$side} {$line->account} ".Money::ofMinor($line->amount, $line->currency)->getAmount();
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    protected function eventsOn(string $stream): array
    {
        $events = [];

        foreach ($this->storedEvents() as $event) {
            if ($event['stream'] === $stream) {
                $events[] = $event['event'];
            }
        }

        return $events;
    }
}
