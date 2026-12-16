<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Process\ShortfallClaim;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

/**
 * Stores a ShortfallClaim: what a settlement knows about the claim it asked a balance to record.
 */
final readonly class ShortfallClaimMapper implements StateMapper
{
    public function stateClass(): string
    {
        return ShortfallClaim::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof ShortfallClaim) {
            throw NoStateMapper::mismatch(ShortfallClaim::class, $state::class);
        }

        return [
            'balance' => Values::id($state->balance),
            'amount' => Values::money($state->amount),
            'recorded' => $state->recorded,
            'settled' => Values::money($state->settled),
            'released' => $state->released,
            'settled_at_release' => Values::money($state->settledAtRelease),
            'release_commanded' => $state->releaseCommanded,
            'superseded' => $state->superseded,
        ];
    }

    public function fromArray(array $data): ShortfallClaim
    {
        $fields = new Fields(ShortfallClaim::class, $data);

        return new ShortfallClaim(
            $fields->id(CustomerBalanceId::class, 'balance'),
            $fields->money('amount'),
            $fields->bool('recorded'),
            $fields->money('settled'),
            $fields->bool('released'),
            $fields->money('settled_at_release'),
            $fields->bool('release_commanded'),
            $fields->bool('superseded'),
        );
    }
}
