<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Testing\Shapes;

use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayEventTranslator;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Laravel\Exceptions\MalformedWebhookPayload;
use JoelButcher\Billing\Laravel\Testing\FakeEventTranslator;
use Psl\Str;

/**
 * Reads the shaped fakes' webhooks, whose fields sit under `subject` and whose card types carry a
 * `card.` prefix, back into the fakes' own shape and hands them to FakeEventTranslator. A webhook
 * with no `subject` is malformed, so a shape that never reached the translator fails loudly.
 */
final readonly class ShapedTranslator implements GatewayEventTranslator
{
    public function __construct(private FakeEventTranslator $fake) {}

    public function translate(RawGatewayEvent $event): iterable
    {
        $subject = $event->payload['subject'] ?? null;

        if (! is_array($subject)) {
            throw MalformedWebhookPayload::missing($event->provider->toString(), $event->type, 'subject');
        }

        $type = Str\strip_prefix($event->type, 'card.');

        if ($type === '') {
            throw MalformedWebhookPayload::missing($event->provider->toString(), $event->type, 'event');
        }

        return $this->fake->translate(new RawGatewayEvent(
            $event->provider,
            $event->eventId,
            $type,
            ['reference' => $subject['ref'] ?? null, ...$subject],
            $event->receivedAt,
        ));
    }
}
