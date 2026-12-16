<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Ports;

use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Laravel\Ports\UlidIdGenerator;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class UlidIdGeneratorTest extends TestCase
{
    public function test_it_is_the_bound_generator(): void
    {
        self::assertInstanceOf(UlidIdGenerator::class, $this->resolve(IdGenerator::class));
    }

    public function test_ids_sort_in_creation_order(): void
    {
        $ids = $this->resolve(IdGenerator::class);

        $generated = [];
        for ($i = 0; $i < 50; $i++) {
            $generated[] = $ids->ulid();
        }

        $sorted = $generated;
        sort($sorted, SORT_STRING);

        self::assertSame($generated, $sorted);
        self::assertCount(50, array_unique($generated));
        self::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $generated[0]);
    }
}
