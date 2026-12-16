<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery\Events;

/**
 * A saga's effect failed on every attempt the failure policy allows, and is parked.
 *
 * Later effects of the same process wait behind it; every other process, in this tenant and
 * others, keeps applying. Nothing is lost: retry it with `php artisan billing:retry effect {id}`
 * once the fault is fixed. Listen for this to page someone. It is dispatched once, when the effect
 * is parked, after the drain's transaction commits.
 */
final readonly class EffectParked
{
    /**
     * @param  int  $id  the row in `billing_process_effects`
     * @param  string  $processKey  the ProcessStateKey::key() of the process that decided it
     * @param  string  $effectClass  the command's class for a command, otherwise the effect's own
     */
    public function __construct(
        public int $id,
        public string $tenantId,
        public string $processKey,
        public string $effectClass,
        public int $attempts,
        public string $error,
    ) {}
}
