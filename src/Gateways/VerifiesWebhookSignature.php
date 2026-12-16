<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use Illuminate\Http\Request;
use Superscript\Monads\Result\Result;

/**
 * Checks that a webhook request really comes from the provider, before anything reads its body.
 *
 * Configure one per provider as `billing.gateways.{provider}.verifier`; it is built from
 * the container, with the provider passed as `$provider`. HmacWebhookSignature covers providers
 * that sign the body with a shared secret. A provider with no verifier has every request refused
 * with a 401. Only a simulated provider may skip verification, with `'verifier' => false`, and
 * the adapter refuses to boot with that in production.
 */
interface VerifiesWebhookSignature
{
    /**
     * @return Result<null, InvalidWebhookSignature>
     */
    public function verify(Request $request): Result;
}
