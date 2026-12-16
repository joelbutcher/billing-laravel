<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use Illuminate\Http\Request;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Ok;

/**
 * Stands in for a provider configured with `'verifier' => false`, and accepts every request. Only
 * a simulated provider should be configured this way; the adapter refuses to boot with it in
 * production.
 */
final readonly class UnverifiedWebhooks implements VerifiesWebhookSignature
{
    public function verify(Request $request): Result
    {
        return Ok(null);
    }
}
