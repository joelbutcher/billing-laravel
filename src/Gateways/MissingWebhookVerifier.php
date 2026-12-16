<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use Illuminate\Http\Request;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;

/**
 * Stands in for a provider with no `verifier` configured, and refuses every request: webhooks
 * fail closed, so a provider is never trusted by omission.
 */
final readonly class MissingWebhookVerifier implements VerifiesWebhookSignature
{
    public function verify(Request $request): Result
    {
        return Err(InvalidWebhookSignature::because('No verifier is configured for this provider.'));
    }
}
