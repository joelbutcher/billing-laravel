<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process;

use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\DeadlineInstruction;
use JoelButcher\Billing\Laravel\Exceptions\UndecodableEffect;
use JoelButcher\Billing\Laravel\Exceptions\UnencodableEffect;
use Throwable;

/**
 * Stores a saga's effect for the few seconds it waits in `billing_process_effects`, and reads it back.
 *
 * Effects are PHP-serialized, then base64-encoded so the private properties' NUL bytes survive a
 * text column on every database. Effects live only until the drain applies them, so this format is
 * not a permanent one the way saga state is. It is still checked on the way out: a row that no
 * longer decodes into the class it was stored as, typically after a deploy renamed that class,
 * throws UndecodableEffect naming the row, and is never applied as something else.
 */
final readonly class EffectCodec
{
    /**
     * @throws UnencodableEffect when the effect holds something PHP cannot serialize
     */
    public function encode(object $effect): string
    {
        try {
            return base64_encode(serialize($effect));
        } catch (Throwable $e) {
            throw UnencodableEffect::for(self::classOf($effect), $e->getMessage());
        }
    }

    /**
     * @param  string  $class  the class the row was stored as, from its `effect_class` column
     *
     * @throws UndecodableEffect
     */
    public function decode(int $rowId, string $class, string $encoded): object
    {
        $serialized = base64_decode($encoded, true);

        if ($serialized === false) {
            throw UndecodableEffect::for($rowId, $class, 'it is not base64');
        }

        set_error_handler(static fn (): bool => true);

        try {
            $effect = unserialize($serialized);
        } catch (Throwable $e) {
            throw UndecodableEffect::for($rowId, $class, $e->getMessage());
        } finally {
            restore_error_handler();
        }

        if (! is_object($effect)) {
            throw UndecodableEffect::for($rowId, $class, 'it is not a serialized object');
        }

        $decoded = self::classOf($effect);

        if ($decoded !== $class) {
            throw UndecodableEffect::for($rowId, $class, "it decodes as {$decoded}");
        }

        return $effect;
    }

    /**
     * What an effect row shows in its `effect_class` column: the command's class for an addressed
     * command, otherwise the effect's own class.
     *
     * @return class-string
     */
    public static function classOf(object $effect): string
    {
        return $effect instanceof AddressedCommand ? $effect->command::class : $effect::class;
    }

    /**
     * What an effect row shows in its `kind` column.
     *
     * @return 'command'|'deadline'|'notification'
     */
    public static function kindOf(object $effect): string
    {
        return match (true) {
            $effect instanceof AddressedCommand => 'command',
            $effect instanceof DeadlineInstruction => 'deadline',
            default => 'notification',
        };
    }
}
