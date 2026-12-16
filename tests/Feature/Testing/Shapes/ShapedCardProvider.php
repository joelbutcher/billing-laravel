<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Testing\Shapes;

use Brick\Money\Money;
use Illuminate\Contracts\Container\Container;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Laravel\Testing\FakeCardProvider;

/**
 * A card provider that speaks its own shape: `{event_id, event: card.{type}, subject: {...}}`.
 */
final class ShapedCardProvider extends FakeCardProvider
{
    public static function register(Container $app, string $name = 'shaped_card'): static
    {
        $card = parent::register($app, $name);
        $app->make('config')->set("billing.gateways.{$name}.reader", ShapedWebhookReader::class);

        return $card;
    }

    protected function envelope(string $eventId, string $type): array
    {
        return ['event_id' => $eventId, 'event' => 'card.'.$type];
    }

    protected function payload(string $type, ExternalRef $reference, Money $amount, array $fields): array
    {
        return ['subject' => [
            'ref' => $reference->id,
            'amount' => $amount->getMinorAmount()->toInt(),
            'currency' => $amount->getCurrency()->getCurrencyCode(),
            ...$fields,
        ]];
    }

    protected static function translator(): string
    {
        return ShapedTranslator::class;
    }
}
