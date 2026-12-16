<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

/**
 * What became of one webhook delivery, as logged in `billing_webhooks.status`.
 */
enum WebhookOutcome: string
{
    /** Its commands were applied. */
    case Processed = 'processed';

    /** The provider sent this event before, and it was processed then. */
    case Duplicate = 'duplicate';

    /** It names a reference the adapter has not recorded yet. A redelivery can still match. */
    case Unmatched = 'unmatched';

    /**
     * It names a reference the adapter recorded, but records nothing, such as news of a payment
     * that changes nothing. It is logged under the reference's tenant.
     */
    case Noted = 'noted';

    /** It is an event the translator does not model. */
    case Ignored = 'ignored';
}
