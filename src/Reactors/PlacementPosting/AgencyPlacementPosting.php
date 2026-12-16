<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors\PlacementPosting;

use EventSauce\EventSourcing\Message;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AgencyChart;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementAggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementRepository;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalOutcome;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalRejection;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsRepository;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Infra\Ledger\AgencyPlacement;
use JoelButcher\Billing\Laravel\Exceptions\AgencyReversalRefused;
use JoelButcher\Billing\Laravel\Exceptions\MismatchedAgencyComponents;
use JoelButcher\Billing\Laravel\Projections\Messages;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;
use function Superscript\Monads\Result\Err;

/**
 * Posts a placement collected as a principal's agent: the gross to `accounts_receivable`, the share
 * owed onward to `principal_creditor:{principal}`, the fee and commission to income, and each tax code
 * to whoever settles it under the principal's terms when the order was placed.
 *
 * It is posted instead of the PlacementPolicy entry, never as well. An order placed with nothing to pay
 * posts nothing. The placement is also booked on its own stream, which decides every later reversal
 * against what earlier ones left:
 *
 * - A refund, credit note or refund to a lender takes its share out of each account the placement
 *   credited. One the placement cannot give back is refused with AgencyReversalRefused. A taxed
 *   placement is reversed only by a transaction that states its tax.
 * - A refund the provider reversed posts the same split the other way round. The placement itself has
 *   no way back, so it goes on counting that refund, and refuses a later one for the same money.
 *
 * RefundPayment asks reversalRefusalFor() first, so such a refund never reaches the provider.
 *
 * An order with no booked placement, such as one placed before this chart was chosen, posts through the
 * PostingPolicies instead.
 *
 * This records what is owed to the principal and nothing more: no regime's rules on segregating,
 * calculating or reconciling other people's money are built in.
 */
final readonly class AgencyPlacementPosting implements PlacementPosting
{
    public function __construct(
        private AgencyPostingPolicy $policy,
        private AgencyChart $chart,
        private AgencyComponentsResolver $components,
        private AgencyPlacementRepository $placements,
        private PrincipalTermsRepository $terms,
    ) {}

    /**
     * @throws MismatchedAgencyComponents when the resolver's components do not add up to the amount due
     */
    public function entryFor(OrderPlaced $placed, Message $message): Option
    {
        $due = $placed->totals->amountDue;

        if (! $due->isPositive()) {
            return None();
        }

        $order = Messages::stream($message);
        $components = $this->components->componentsFor($placed, $order);

        if (! $components->total()->isEqualTo($due)) {
            throw MismatchedAgencyComponents::for($order, $due, $components->total());
        }

        $components = $components->settledUnder(
            $this->terms->retrieve(PrincipalTermsId::forPrincipal($components->principal)),
            $placed->placedAt,
        );

        $this->placements->persist(AgencyPlacement::book(
            AgencyPlacementId::forOrder(OrderId::fromString($order)),
            $components,
            $placed->placedAt,
        ));

        return Some($this->policy->postPlacement(
            JournalSource::fromEvent('billing.order.placed:'.$order),
            $placed->placedAt,
            $components,
            $this->chart,
        ));
    }

    /**
     * @throws AgencyReversalRefused when the placement has less left than the reversal takes or is taxed
     *                               and the reversal states no tax, or the reversal covers several orders
     */
    public function reversalEntryFor(Transaction $reversal, OrderId ...$orders): Option
    {
        if (count($orders) > 1) {
            throw AgencyReversalRefused::acrossSeveralOrders($reversal);
        }

        foreach ($orders as $order) {
            $placement = $this->placements->retrieve(AgencyPlacementId::forOrder($order));

            if ($placement->aggregateRootVersion() === 0) {
                return None();
            }

            /** @var AgencyReversalOutcome $outcome */
            $outcome = self::reverse($placement, $reversal)->unwrapOrElse(
                static fn (string $why) => throw AgencyReversalRefused::because($order->toString(), $reversal, $why),
            );
            $this->placements->persist($placement);

            return Some($this->policy->postReversal($reversal, $outcome->split, $this->chart));
        }

        return None();
    }

    public function reversalRefusalFor(Transaction $reversal, OrderId $order): Option
    {
        $placement = $this->placements->retrieve(AgencyPlacementId::forOrder($order));

        // Decided on a copy that is never persisted.
        return $placement->aggregateRootVersion() === 0 ? None() : self::reverse($placement, $reversal)->err();
    }

    public function restorationEntryFor(Transaction $restoration, Transaction $reversal, OrderId ...$orders): Option
    {
        // The placement answers a reversal it has already recorded with the split it decided then.
        return $this->reversalEntryFor($reversal, ...$orders)->map(
            static fn (JournalEntry $entry): JournalEntry => $entry->reversedAs(
                JournalSource::fromTransaction($restoration->id),
                $restoration->occurredAt,
            ),
        );
    }

    /**
     * @return Result<AgencyReversalOutcome, string>
     */
    private static function reverse(AgencyPlacementAggregateRoot $placement, Transaction $reversal): Result
    {
        try {
            return $placement->reverse($reversal)->mapErr(static fn (AgencyReversalRejection $rejection): string => $rejection->message);
        } catch (InvalidArgumentException $unfit) {
            return Err($unfit->getMessage());
        }
    }
}
