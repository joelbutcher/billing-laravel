<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process;

use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTargetResolver;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Laravel\Projections\AvailableBalances;

/**
 * Answers the read-side question a saga asks before it handles a message, from the projections.
 *
 * Each answer is wrapped with the request that produced it, so the saga can check it matches what
 * it asked and moves no money on a mismatch. The read models answer in the order the orders were
 * named, which is the priority a multi-order finance advance funds in. A request naming no funding
 * source for an allocated-by question cannot be answered, so it gets no facts at all.
 */
final readonly class FactResolver
{
    public function __construct(
        private ObligationTargetResolver $obligations,
        private AvailableBalances $balances,
    ) {}

    public function resolve(FactRequest $request): ProcessFacts
    {
        return match ($request->kind) {
            FactKind::Outstanding => ProcessFacts::forRequest(
                $request,
                ...$this->obligations->outstanding(...$request->orders),
            ),
            FactKind::AllocatedBySource => $request->fundingSource->mapOrElse(
                static fn (): ProcessFacts => ProcessFacts::none(),
                fn (string $source): ProcessFacts => ProcessFacts::forRequest(
                    $request,
                    ...$this->obligations->allocatedBy($source, ...$request->orders),
                ),
            ),
            FactKind::AvailableBalance => ProcessFacts::forBalances(
                $request,
                ...$this->balances->availableFor(...$request->orders),
            ),
        };
    }
}
