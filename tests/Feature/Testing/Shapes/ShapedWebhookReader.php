<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Testing\Shapes;

use Brick\DateTime\Instant;
use Illuminate\Http\Request;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\Gateways\ReadsWebhookEvents;
use JoelButcher\Billing\Laravel\Gateways\UnreadableWebhook;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Reads a webhook that carries its event id as `event_id` and its type as `event`.
 */
final readonly class ShapedWebhookReader implements ReadsWebhookEvents
{
    public function read(Request $request, Provider $provider, Instant $receivedAt): Result
    {
        $body = $request->json()->all();
        $id = $body['event_id'] ?? null;
        $type = $body['event'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($type) || $type === '') {
            return Err(UnreadableWebhook::because('The body has no string `event_id` and `event`.'));
        }

        return Ok(new RawGatewayEvent($provider, $id, $type, $body, $receivedAt));
    }
}
