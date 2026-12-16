<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Exceptions\UnprojectableMessage;

/**
 * Reads the fields every stored message carries, refusing a message that lacks one.
 */
final class Messages
{
    /**
     * @throws UnprojectableMessage
     */
    public static function eventId(Message $message): string
    {
        return self::header($message, Header::EVENT_ID);
    }

    /**
     * @throws UnprojectableMessage
     */
    public static function tenant(Message $message): TenantId
    {
        return TenantId::fromString(self::header($message, MessageHeaders::TENANT_ID));
    }

    /**
     * The id of the stream the message was recorded on.
     *
     * @throws UnprojectableMessage
     */
    public static function stream(Message $message): string
    {
        return $message->aggregateRootId()?->toString()
            ?? throw UnprojectableMessage::withoutStream($message->payload()::class);
    }

    /**
     * When the message was recorded, to the microsecond, from its time-of-recording header. Use it
     * for a fact whose event carries no time of its own.
     */
    public static function recordedAt(Message $message): Instant
    {
        return Instants::fromNative($message->timeOfRecording());
    }

    private static function header(Message $message, string $name): string
    {
        $value = $message->header($name);

        return is_string($value) && $value !== ''
            ? $value
            : throw UnprojectableMessage::missingHeader($name, $message->payload()::class);
    }
}
