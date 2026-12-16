<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use JoelButcher\Billing\Laravel\Reactors\PlacementPosting\AgencyComponentsResolver;
use LogicException;

/**
 * Thrown when an agency chart is chosen but nothing says how an order's amount splits into
 * the share owed onward, the fee, the commission and the tax. Bind an AgencyComponentsResolver in a
 * service provider's register() method.
 */
final class AgencyResolverNotBound extends LogicException implements BillingException
{
    public static function forChart(string $chart): self
    {
        return new self(
            'billing.ledger.chart is "'.$chart.'", but no '.AgencyComponentsResolver::class.' is bound. '
            .'Bind one that splits each placed order into what is owed onward, the fee, the commission and the tax.',
        );
    }
}
