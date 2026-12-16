<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Process\PendingFunding;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

/**
 * Stores a PendingFunding: value a settlement owns but has not yet offered to an obligation.
 */
final readonly class PendingFundingMapper implements StateMapper
{
    public function stateClass(): string
    {
        return PendingFunding::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof PendingFunding) {
            throw NoStateMapper::mismatch(PendingFunding::class, $state::class);
        }

        return [
            'source' => Values::fundingSource($state->source),
            'amount' => Values::money($state->amount),
        ];
    }

    public function fromArray(array $data): PendingFunding
    {
        $fields = new Fields(PendingFunding::class, $data);

        return new PendingFunding($fields->fundingSource('source'), $fields->money('amount'));
    }
}
