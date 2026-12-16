<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Process\QueuedTopUpClaim;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

/**
 * Stores a QueuedTopUpClaim: a later claim on a top-up, waiting for the open episode to end.
 */
final readonly class QueuedTopUpClaimMapper implements StateMapper
{
    public function stateClass(): string
    {
        return QueuedTopUpClaim::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof QueuedTopUpClaim) {
            throw NoStateMapper::mismatch(QueuedTopUpClaim::class, $state::class);
        }

        return [
            'claim' => Values::money($state->claim),
            'dispute' => $state->dispute,
            'resolution' => Values::option($state->resolution, static fn (string $value): string => $value),
            'outcome' => Values::option($state->outcome, Values::enum(...)),
        ];
    }

    public function fromArray(array $data): QueuedTopUpClaim
    {
        $fields = new Fields(QueuedTopUpClaim::class, $data);

        return new QueuedTopUpClaim(
            $fields->money('claim'),
            $fields->string('dispute'),
            $fields->optionalString('resolution'),
            $fields->optionalEnum(DisputeOutcome::class, 'outcome'),
        );
    }
}
