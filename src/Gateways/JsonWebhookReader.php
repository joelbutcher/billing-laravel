<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use Brick\DateTime\Instant;
use Illuminate\Http\Request;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Reads a JSON webhook whose body carries the provider's event id as `id` and its type as `type`.
 * The whole body is the event's payload.
 */
final readonly class JsonWebhookReader implements ReadsWebhookEvents
{
    public function read(Request $request, Provider $provider, Instant $receivedAt): Result
    {
        $body = $request->json()->all();
        $id = $body['id'] ?? null;
        $type = $body['type'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($type) || $type === '') {
            return Err(UnreadableWebhook::because('The body has no string `id` and `type`.'));
        }

        return Ok(new RawGatewayEvent($provider, $id, $type, $body, $receivedAt));
    }
}
