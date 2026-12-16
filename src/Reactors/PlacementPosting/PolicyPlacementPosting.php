<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors\PlacementPosting;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\PlacementPolicy;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Laravel\Projections\Messages;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * Posts a placement with the bound PlacementPolicy: the gross to `accounts_receivable`, the net to
 * revenue (or deferred revenue) and each tax code's total to its liability. What is given back later
 * posts through the PostingPolicies, against contra-income.
 */
final readonly class PolicyPlacementPosting implements PlacementPosting
{
    public function __construct(
        private PlacementPolicy $policy,
        private ChartOfAccounts $chart,
    ) {}

    public function entryFor(OrderPlaced $placed, Message $message): Option
    {
        return $this->policy->postPlacement(
            JournalSource::fromEvent('billing.order.placed:'.Messages::stream($message)),
            $placed->placedAt,
            $placed->totals,
            $this->chart,
        );
    }

    public function reversalEntryFor(Transaction $reversal, OrderId ...$orders): Option
    {
        return None();
    }

    public function reversalRefusalFor(Transaction $reversal, OrderId $order): Option
    {
        return None();
    }

    public function restorationEntryFor(Transaction $restoration, Transaction $reversal, OrderId ...$orders): Option
    {
        return None();
    }
}
