<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackPhase;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackState;
use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;
use Psl\Vec;

/**
 * Stores what a top-up chargeback saga keeps: the top-up, the balance it funded, the open claim and
 * the claims waiting behind it.
 */
final readonly class PrepaymentChargebackStateMapper implements StateMapper
{
    public function __construct(private QueuedTopUpClaimMapper $claims = new QueuedTopUpClaimMapper) {}

    public function stateClass(): string
    {
        return PrepaymentChargebackState::class;
    }

    public function toArray(object $state): array
    {
        if (! $state instanceof PrepaymentChargebackState) {
            throw NoStateMapper::mismatch(PrepaymentChargebackState::class, $state::class);
        }

        return [
            'phase' => Values::enum($state->phase),
            'payment' => Values::option($state->payment, Values::id(...)),
            'balance' => Values::option($state->balance, Values::id(...)),
            'claim' => Values::option($state->claim, Values::money(...)),
            'dispute' => Values::option($state->dispute, static fn (string $value): string => $value),
            'resolution' => Values::option($state->resolution, static fn (string $value): string => $value),
            'outcome' => Values::option($state->outcome, Values::enum(...)),
            'handled' => Values::ids($state->handled),
            'queued' => Vec\map($state->queued, $this->claims->toArray(...)),
        ];
    }

    public function fromArray(array $data): PrepaymentChargebackState
    {
        $fields = new Fields(PrepaymentChargebackState::class, $data);

        return new PrepaymentChargebackState(
            $fields->enum(PrepaymentChargebackPhase::class, 'phase'),
            $fields->optionalId(PaymentId::class, 'payment'),
            $fields->optionalId(CustomerBalanceId::class, 'balance'),
            $fields->optionalMoney('claim'),
            $fields->optionalString('dispute'),
            $fields->optionalString('resolution'),
            $fields->optionalEnum(DisputeOutcome::class, 'outcome'),
            $fields->ids(EventId::class, 'handled'),
            $fields->nestedList('queued', $this->claims->fromArray(...)),
        );
    }
}
