<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\SettlementReconciliationState;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

/**
 * Stores the report a reconciliation saga opened, with its settlement date, and the discrepancies
 * it has already escalated. Both are needed: without the date it can no longer age a discrepancy,
 * so it stops escalating.
 */
final readonly class SettlementReconciliationStateMapper implements StateMapper
{
    public function __construct(private OpenedSettlementReportMapper $reports = new OpenedSettlementReportMapper) {}

    public function stateClass(): string
    {
        return SettlementReconciliationState::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof SettlementReconciliationState) {
            throw NoStateMapper::mismatch(SettlementReconciliationState::class, $state::class);
        }

        return [
            'report' => Values::option($state->report, $this->reports->toArray(...)),
            'escalated' => Values::ids($state->escalated),
        ];
    }

    public function fromArray(array $data): SettlementReconciliationState
    {
        $fields = new Fields(SettlementReconciliationState::class, $data);

        return new SettlementReconciliationState(
            $fields->optionalNested('report', $this->reports->fromArray(...)),
            $fields->ids(EventId::class, 'escalated'),
        );
    }
}
