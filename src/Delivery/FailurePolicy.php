<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/**
 * How often a message or an effect that keeps failing is tried again, and when it is parked.
 *
 * Attempt n that fails is retried no sooner than `backoffSeconds * 2^(n-1)` seconds later, capped
 * at `maxBackoffSeconds`. The attempt that reaches `maxAttempts` parks the item instead: it is
 * tried no more until an operator retries it with `billing:retry`. Read from
 * `billing.failures`.
 */
final readonly class FailurePolicy
{
    /**
     * @throws InvalidArgumentException when max_attempts is below 1 or a back-off is negative
     */
    public function __construct(
        public int $maxAttempts = 5,
        public int $backoffSeconds = 30,
        public int $maxBackoffSeconds = 600,
    ) {
        if ($maxAttempts < 1 || $backoffSeconds < 0 || $maxBackoffSeconds < 0) {
            throw new InvalidArgumentException('billing.failures needs max_attempts of at least 1 and non-negative back-offs.');
        }
    }

    public static function fromConfig(Repository $config): self
    {
        $failures = $config->get('billing.failures');
        $failures = is_array($failures) ? $failures : [];

        $read = static fn (string $key, int $default): int => is_numeric($failures[$key] ?? null) ? (int) $failures[$key] : $default;

        return new self($read('max_attempts', 5), $read('backoff_seconds', 30), $read('max_backoff_seconds', 600));
    }

    /**
     * Whether the attempt just made, the $attempts-th, was the last one allowed.
     */
    public function parksAfter(int $attempts): bool
    {
        return $attempts >= $this->maxAttempts;
    }

    /**
     * How long to wait, in seconds, after the $attempts-th failed attempt before trying again.
     */
    public function delayAfter(int $attempts): int
    {
        if ($this->backoffSeconds === 0) {
            return 0;
        }

        $delay = $this->backoffSeconds * 2 ** min(max($attempts - 1, 0), 30);

        return min($delay, $this->maxBackoffSeconds);
    }
}
