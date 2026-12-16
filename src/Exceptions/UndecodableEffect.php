<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use RuntimeException;

/**
 * Thrown when a stored effect no longer decodes into the class it was stored as.
 *
 * This usually follows a deploy that renamed or removed a command, deadline or notification class
 * while its effect was still waiting in `billing_process_effects`. The drain records it as a failure,
 * tries again after a back-off and parks it after its last attempt; later effects of the same process
 * wait behind it, because applying them ahead of it would break the order the saga decided them in.
 * Restore the class, or repair the row, then `php artisan billing:retry effect {id}`.
 */
final class UndecodableEffect extends RuntimeException implements BillingException
{
    public static function for(int $rowId, string $class, string $reason): self
    {
        return new self("Effect row {$rowId} ({$class}) cannot be decoded: {$reason}.");
    }
}
