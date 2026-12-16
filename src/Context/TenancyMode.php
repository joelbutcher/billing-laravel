<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Context;

use JoelButcher\Billing\Laravel\Exceptions\InvalidTenancyMode;

/**
 * Whether the application has one tenant or many, read from billing.tenancy.mode.
 */
enum TenancyMode: string
{
    /** Every message carries the single tenant, and nothing has to set it. */
    case Single = 'single';

    /** Every unit of work sets its own tenant, and work outside one is refused. */
    case Multi = 'multi';

    /**
     * @throws InvalidTenancyMode when the value names neither mode
     */
    public static function fromConfig(mixed $mode): self
    {
        return is_string($mode) && ($known = self::tryFrom($mode)) !== null
            ? $known
            : throw InvalidTenancyMode::named(is_scalar($mode) ? (string) $mode : get_debug_type($mode));
    }
}
