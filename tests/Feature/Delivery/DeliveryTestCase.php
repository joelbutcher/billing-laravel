<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use Closure;
use EventSauce\EventSourcing\Header;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\AddOrderLine;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Command\PlaceOrder;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;
use JoelButcher\Billing\Laravel\Delivery\Relay;
use JoelButcher\Billing\Laravel\Process\EffectOutbox;
use JoelButcher\Billing\Laravel\Tests\TestCase;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Option\None;

/**
 * Drives flows through the command bus, the relay and the effect drain by hand.
 *
 * The relay and drain jobs are faked, so nothing runs until a test relays or drains, and each step
 * can be asserted on its own.
 */
abstract class DeliveryTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([RelayMessages::class, ApplyEffects::class]);
    }

    protected function send(object $command, OrderId $target, string $tenant = 'tenant-1', string $correlation = 'corr-1'): void
    {
        $bus = $this->resolve(CommandBus::class);

        $this->as($tenant, $correlation, static fn () => $bus->dispatch(AddressedCommand::of($target, $command)));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    protected function as(string $tenant, string $correlation, Closure $work): mixed
    {
        $correlations = $this->resolve(CorrelationContext::class);

        return $this->resolve(TenantContext::class)->within(
            TenantId::fromString($tenant),
            static fn () => $correlations->within(CorrelationId::fromString($correlation), $work),
        );
    }

    protected function draft(string $order, string $tenant = 'tenant-1', string $correlation = 'corr-1'): OrderId
    {
        $id = OrderId::fromString($order);

        $this->send(new DraftOrder($id, CustomerId::fromString('cus-'.$order), OrderOrigin::Checkout, Currency::of('GBP')), $id, $tenant, $correlation);
        $this->send(new AddOrderLine(new OrderLine(LineId::fromString('line-1'), new None, 'Annual plan', 1, Money::of('100.00', 'GBP'), [], [], Money::of('100.00', 'GBP'))), $id, $tenant, $correlation);

        return $id;
    }

    protected function place(OrderId $order, string $tenant = 'tenant-1', string $correlation = 'corr-1', ?Instant $at = null): void
    {
        $this->send(new PlaceOrder($at ?? Instants::now($this->resolve(ClockInterface::class))), $order, $tenant, $correlation);
    }

    protected function runCommand(string $command): void
    {
        $pending = $this->artisan($command);
        self::assertInstanceOf(PendingCommand::class, $pending);

        $pending->assertSuccessful()->run();
    }

    protected function relay(): int
    {
        $relay = $this->resolve(Relay::class);
        $total = 0;

        while (($relayed = $relay->relayBatch()) > 0) {
            $total += $relayed;
        }

        if ($relay->failures() !== []) {
            throw $relay->failures()[0];
        }

        return $total;
    }

    protected function drain(): int
    {
        $outbox = $this->resolve(EffectOutbox::class);
        $drained = $outbox->drain();

        if ($outbox->failures() !== []) {
            throw $outbox->failures()[0];
        }

        return $drained;
    }

    /**
     * A database value that must be a whole number, such as an id or an attempt count.
     */
    protected static function int(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    /**
     * A database value that must be a string, such as a stored error.
     */
    protected static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * @return list<array{event: string, stream: string, tenant: mixed, correlation: mixed, causation: mixed}>
     */
    protected function storedEvents(): array
    {
        $events = [];

        foreach (DB::table('billing_events')->orderBy('id')->get() as $row) {
            /** @var object{payload: string} $row */
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $headers = $payload['headers'] ?? null;
            self::assertIsArray($headers);

            $events[] = [
                'event' => is_string($headers[Header::EVENT_TYPE] ?? null) ? $headers[Header::EVENT_TYPE] : '',
                'stream' => is_string($headers[Header::AGGREGATE_ROOT_ID] ?? null) ? $headers[Header::AGGREGATE_ROOT_ID] : '',
                'tenant' => $headers['tenant_id'] ?? null,
                'correlation' => $headers['correlation_id'] ?? null,
                'causation' => $headers['causation_id'] ?? null,
            ];
        }

        return $events;
    }

    /**
     * @return list<string>
     */
    protected function pendingEffectClasses(?string $tenant = null): array
    {
        $query = DB::table('billing_process_effects')->whereNull('applied_at')->orderBy('id');

        if ($tenant !== null) {
            $query->where('tenant_id', $tenant);
        }

        return array_values(array_map(static fn (mixed $class): string => is_string($class) ? $class : '', $query->pluck('effect_class')->all()));
    }
}
