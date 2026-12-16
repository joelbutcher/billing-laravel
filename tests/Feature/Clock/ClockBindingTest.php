<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Clock;

use Brick\DateTime\Clock\FixedClock;
use Brick\DateTime\Instant;
use Brick\Money\Currency;
use DateTimeImmutable;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Clock\BrickClock;
use JoelButcher\Billing\Laravel\Clock\CarbonClock;
use JoelButcher\Billing\Laravel\Exceptions\InvalidClockDriver;
use JoelButcher\Billing\Laravel\Tests\Feature\Commands\CommandTestCase;
use Psr\Clock\ClockInterface;

final class ClockBindingTest extends CommandTestCase
{
    public function test_carbon_is_bound_by_default(): void
    {
        self::assertSame('carbon', config('billing.clock.driver'));
        self::assertInstanceOf(CarbonClock::class, $this->resolve(ClockInterface::class));
        self::assertSame($this->resolve(ClockInterface::class), $this->resolve(ClockInterface::class));
    }

    public function test_the_brick_driver_binds_the_bridge(): void
    {
        $this->useDriver('brick');

        self::assertInstanceOf(BrickClock::class, $this->resolve(ClockInterface::class));
    }

    public function test_an_unknown_driver_is_refused_with_its_name(): void
    {
        $this->useDriver('sundial');

        $this->expectException(InvalidClockDriver::class);
        $this->expectExceptionMessage('"sundial"');

        $this->application()->make(ClockInterface::class);
    }

    public function test_time_of_recording_and_command_time_come_from_one_clock(): void
    {
        $this->travelTo('2026-01-01 09:30:00.123456');
        $order = OrderId::fromString('ord-1');

        $this->dispatch($order, new DraftOrder($order, CustomerId::fromString('cus-1'), OrderOrigin::Checkout, Currency::of('GBP')));

        $headers = $this->storedPayloads()[0]['headers'] ?? null;
        self::assertIsArray($headers);
        $recorded = $headers[Header::TIME_OF_RECORDING] ?? null;
        self::assertIsString($recorded);
        $recordedAt = DateTimeImmutable::createFromFormat(Message::TIME_OF_RECORDING_FORMAT, $recorded);
        self::assertInstanceOf(DateTimeImmutable::class, $recordedAt);

        $now = Instants::now($this->resolve(ClockInterface::class));
        self::assertTrue(Instants::fromNative($recordedAt)->isEqualTo($now), "Recorded at {$recorded}, but the clock reads {$now}.");
        self::assertSame(123_456_000, $now->getNano());
    }

    public function test_time_of_recording_is_read_from_the_bound_clock(): void
    {
        $instant = Instant::of(1_800_000_000, 123_456_000);
        $this->application()->instance(ClockInterface::class, new BrickClock(new FixedClock($instant)));
        $order = OrderId::fromString('ord-1');

        $this->dispatch($order, new DraftOrder($order, CustomerId::fromString('cus-1'), OrderOrigin::Checkout, Currency::of('GBP')));

        $headers = $this->storedPayloads()[0]['headers'] ?? null;
        self::assertIsArray($headers);
        $recorded = $headers[Header::TIME_OF_RECORDING] ?? null;
        self::assertIsString($recorded);
        $recordedAt = DateTimeImmutable::createFromFormat(Message::TIME_OF_RECORDING_FORMAT, $recorded);
        self::assertInstanceOf(DateTimeImmutable::class, $recordedAt);

        self::assertTrue(Instants::fromNative($recordedAt)->isEqualTo($instant), "Recorded at {$recorded}, not {$instant}.");
    }

    private function useDriver(string $driver): void
    {
        $this->application()->make('config')->set('billing.clock.driver', $driver);
        $this->application()->forgetInstance(ClockInterface::class);
    }
}
