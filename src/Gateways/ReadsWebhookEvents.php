<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use Brick\DateTime\Instant;
use Illuminate\Http\Request;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Superscript\Monads\Result\Result;

/**
 * Reads a verified webhook request into the provider's event id, its type and its payload.
 *
 * JsonWebhookReader is used unless `billing.gateways.{provider}.reader` names another.
 * Write one when a provider puts its event id or type somewhere other than the JSON body's `id` and
 * `type`.
 */
interface ReadsWebhookEvents
{
    /**
     * @return Result<RawGatewayEvent, UnreadableWebhook>
     */
    public function read(Request $request, Provider $provider, Instant $receivedAt): Result;
}
