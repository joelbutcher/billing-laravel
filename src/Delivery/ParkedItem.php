<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery;

/**
 * One parked message or effect, as an operator sees it.
 */
final readonly class ParkedItem
{
    public const string MESSAGE = 'message';

    public const string EFFECT = 'effect';

    /**
     * @param  self::MESSAGE|self::EFFECT  $kind
     * @param  string  $subject  the stored event name of a message, the class of an effect
     * @param  ?string  $holding  what it holds back: the stream id of a message, the process key of an effect
     */
    public function __construct(
        public string $kind,
        public int $id,
        public ?string $tenantId,
        public string $subject,
        public ?string $holding,
        public int $attempts,
        public ?string $parkedAt,
        public ?string $lastError,
    ) {}
}
