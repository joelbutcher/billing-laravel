<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Gateways;

use Illuminate\Http\Request;
use JoelButcher\Billing\Laravel\Gateways\InvalidWebhookSignature;
use JoelButcher\Billing\Laravel\Gateways\VerifiesWebhookSignature;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Accepts a request only when it carries the header `X-Acme-Signature: good`.
 */
final readonly class RefusingVerifier implements VerifiesWebhookSignature
{
    public function verify(Request $request): Result
    {
        return $request->header('X-Acme-Signature') === 'good'
            ? Ok(null)
            : Err(InvalidWebhookSignature::because('the signature does not match'));
    }
}
