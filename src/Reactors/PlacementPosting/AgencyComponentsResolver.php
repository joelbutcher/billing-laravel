<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors\PlacementPosting;

use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;

/**
 * Splits a placed order into the share owed onward to its principal, your fee, your commission and the
 * tax under each code.
 *
 * Bind one when `billing.ledger.chart` is `agency` or `agency_segregated`. Only you know the split: it
 * comes from the product, the principal's terms and your agreement with them. The components must add up
 * to the order's amount due exactly. Leave out who settles each tax code: the principal's terms stream
 * says so, and the adapter applies them.
 */
interface AgencyComponentsResolver
{
    public function componentsFor(OrderPlaced $placed, string $orderId): AgencyComponents;
}
