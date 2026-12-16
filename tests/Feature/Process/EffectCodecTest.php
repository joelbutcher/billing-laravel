<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Laravel\Exceptions\UndecodableEffect;
use JoelButcher\Billing\Laravel\Exceptions\UnencodableEffect;
use JoelButcher\Billing\Laravel\Process\EffectCodec;
use PHPUnit\Framework\TestCase;

final class EffectCodecTest extends TestCase
{
    public function test_an_effect_survives_a_round_trip_without_nul_bytes(): void
    {
        $codec = new EffectCodec;
        $effect = AddressedCommand::causedBy(
            OrderId::fromString('ord-1'),
            new SetPaymentDeadline(DeadlineId::fromString('deadline-1'), Instant::of(1_800_000_000, 5)),
            'cause-1',
        );

        $encoded = $codec->encode($effect);

        self::assertStringNotContainsString("\0", $encoded);
        self::assertEquals($effect, $codec->decode(1, SetPaymentDeadline::class, $encoded));
    }

    public function test_a_row_that_is_not_an_encoded_effect_names_its_row_and_class(): void
    {
        $this->expectException(UndecodableEffect::class);
        $this->expectExceptionMessage('Effect row 42 ('.SetPaymentDeadline::class.')');

        new EffectCodec()->decode(42, SetPaymentDeadline::class, base64_encode('not serialized'));
    }

    public function test_a_row_that_decodes_as_another_class_is_refused(): void
    {
        $codec = new EffectCodec;
        $renamed = str_replace('SetPaymentDeadline', 'SetPaymentDeadlinX', (string) base64_decode($codec->encode(
            AddressedCommand::of(OrderId::fromString('ord-1'), new SetPaymentDeadline(DeadlineId::fromString('d'), Instant::of(0))),
        )));

        $this->expectException(UndecodableEffect::class);
        $this->expectExceptionMessage('__PHP_Incomplete_Class');

        $codec->decode(7, SetPaymentDeadline::class, base64_encode($renamed));
    }

    public function test_an_effect_holding_a_closure_cannot_be_stored(): void
    {
        $this->expectException(UnencodableEffect::class);
        $this->expectExceptionMessage(UnstorableNotification::class);

        new EffectCodec()->encode(new UnstorableNotification(static fn (): null => null));
    }
}
