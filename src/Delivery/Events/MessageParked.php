<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery\Events;

/**
 * An outbox message failed delivery on every attempt the failure policy allows, and is parked.
 *
 * Later messages of the same stream wait behind it; every other stream is still delivered. Nothing
 * is lost: retry it with `php artisan billing:retry message {id}` once the fault is fixed. Listen for
 * this to page someone. It is dispatched once, when the message is parked.
 */
final readonly class MessageParked
{
    /**
     * @param  int  $id  the row in `billing_message_outbox`
     * @param  ?string  $eventType  the stored event name, such as `billing.order.placed`
     * @param  ?string  $streamId  the aggregate root id the message was recorded on
     */
    public function __construct(
        public int $id,
        public ?string $tenantId,
        public ?string $eventType,
        public ?string $streamId,
        public int $attempts,
        public string $error,
    ) {}
}
