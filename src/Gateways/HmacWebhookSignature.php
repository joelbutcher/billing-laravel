<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\Exceptions\MisconfiguredGateway;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Verifies a webhook signed with a shared secret: the signature header carries the hex HMAC-SHA256
 * of the raw request body, keyed by the secret.
 *
 * Configure it on a provider with the secret, and optionally the header the provider signs in:
 *
 * ```php
 * 'acme' => [
 *     // ...
 *     'verifier' => HmacWebhookSignature::class,
 *     'signing' => [
 *         'secret' => env('ACME_WEBHOOK_SECRET'),
 *         'header' => 'X-Acme-Signature',        // optional: X-Billing-Signature by default
 *     ],
 * ],
 * ```
 *
 * The comparison is constant-time. The fake providers sign their webhooks this way, and a
 * simulated provider can sign its own with sign().
 */
final readonly class HmacWebhookSignature implements VerifiesWebhookSignature
{
    public const string DEFAULT_HEADER = 'X-Billing-Signature';

    /** @var non-empty-string */
    private string $secret;

    /** @var non-empty-string */
    private string $header;

    /**
     * @throws MisconfiguredGateway when the provider has no `signing.secret`
     */
    public function __construct(Provider $provider, Repository $config)
    {
        $signing = $config->get("billing.gateways.{$provider->toString()}.signing");
        [$this->secret, $this->header] = self::settings($provider->toString(), is_array($signing) ? $signing : []);
    }

    /**
     * The secret and header a provider's `signing` config names.
     *
     * @param  array<mixed>  $signing
     * @return array{non-empty-string, non-empty-string}
     *
     * @throws MisconfiguredGateway when the secret is missing or empty
     */
    public static function settings(string $provider, array $signing): array
    {
        $secret = $signing['secret'] ?? null;
        $header = $signing['header'] ?? self::DEFAULT_HEADER;

        if (! is_string($secret) || $secret === '') {
            throw MisconfiguredGateway::missingSigningSecret($provider);
        }

        return [$secret, is_string($header) && $header !== '' ? $header : self::DEFAULT_HEADER];
    }

    public function verify(Request $request): Result
    {
        $signature = $request->headers->get($this->header);

        if (! is_string($signature) || $signature === '') {
            return Err(InvalidWebhookSignature::because("The request has no {$this->header} header."));
        }

        return hash_equals($this->sign($request->getContent()), $signature)
            ? Ok(null)
            : Err(InvalidWebhookSignature::because("The {$this->header} header does not match the body."));
    }

    /**
     * The signature of a body, as the provider would put it in the header.
     */
    public function sign(string $body): string
    {
        return hash_hmac('sha256', $body, $this->secret);
    }

    /**
     * The header the signature travels in.
     *
     * @return non-empty-string
     */
    public function header(): string
    {
        return $this->header;
    }
}
