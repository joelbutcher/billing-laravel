<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Process\OpenedSettlementReport;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

/**
 * Stores an OpenedSettlementReport: the report a reconciliation saga opened, and when it settled.
 */
final readonly class OpenedSettlementReportMapper implements StateMapper
{
    public function stateClass(): string
    {
        return OpenedSettlementReport::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof OpenedSettlementReport) {
            throw NoStateMapper::mismatch(OpenedSettlementReport::class, $state::class);
        }

        return [
            'settlement' => Values::id($state->settlement),
            'settled_at' => Values::instant($state->settledAt),
        ];
    }

    public function fromArray(array $data): OpenedSettlementReport
    {
        $fields = new Fields(OpenedSettlementReport::class, $data);

        return new OpenedSettlementReport($fields->id(SettlementId::class, 'settlement'), $fields->instant('settled_at'));
    }
}
