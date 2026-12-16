<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process\State;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\Process\State\StateMappers;
use PHPUnit\Framework\TestCase;

/**
 * Round-trips saga state through the shipped mappers and through JSON, as the process store does.
 */
abstract class MapperTestCase extends TestCase
{
    protected static function roundTrip(object $state): object
    {
        $mappers = StateMappers::shipped();
        $json = json_encode($mappers->toArray($state), JSON_THROW_ON_ERROR);
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $mappers->fromArray($state::class, $data);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function stored(object $state): array
    {
        $data = json_decode(json_encode(StateMappers::shipped()->toArray($state), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    protected static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    protected static function at(int $second, int $nano = 0): Instant
    {
        return Instant::of(1_800_000_000 + $second, $nano);
    }

    protected static function ref(string $type, string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('acme'), $type, $id);
    }

    /**
     * A movement that has been raised, has recorded allocation twice and has spilled once.
     */
    protected static function movement(string $order = 'ord-1', string $prefix = 'evt'): PendingMovement
    {
        $id = OrderId::fromString($order);
        $obligation = ObligationRef::forLine($id, LineId::fromString('line-1'));

        return PendingMovement::of($id, $obligation, self::gbp('100.00'))
            ->expecting(self::gbp('20.00'))
            ->record(EventId::fromString("{$prefix}-1"), $obligation, self::gbp('70.00'))
            ->spill(EventId::fromString("{$prefix}-2"), self::gbp('5.00'))
            ->record(EventId::fromString("{$prefix}-3"), $obligation, self::gbp('10.00'));
    }

    /**
     * A movement nothing has been recorded against yet, on the order as a whole.
     */
    protected static function freshMovement(string $order = 'ord-1'): PendingMovement
    {
        $id = OrderId::fromString($order);

        return PendingMovement::of($id, ObligationRef::forOrder($id), self::gbp('42.00'));
    }
}
