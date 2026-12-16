<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Ports;

use Illuminate\Support\Str;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;

/**
 * Mints ULIDs, which sort in the order they were created.
 */
final readonly class UlidIdGenerator implements IdGenerator
{
    public function ulid(): string
    {
        return (string) Str::ulid();
    }
}
