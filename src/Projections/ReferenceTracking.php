<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections;

/**
 * The references GatewayReferences::resolve() matched, per open tracking() call.
 *
 * @internal
 */
final class ReferenceTracking
{
    /** @var list<list<RecordedReference>> */
    private array $frames = [];

    public function open(): void
    {
        $this->frames[] = [];
    }

    /**
     * @return list<RecordedReference>
     */
    public function close(): array
    {
        return array_pop($this->frames) ?? [];
    }

    public function matched(RecordedReference $known): void
    {
        foreach (array_keys($this->frames) as $frame) {
            $this->frames[$frame][] = $known;
        }
    }
}
