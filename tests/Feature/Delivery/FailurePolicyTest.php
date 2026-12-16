<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use InvalidArgumentException;
use JoelButcher\Billing\Laravel\Delivery\FailurePolicy;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class FailurePolicyTest extends TestCase
{
    public function test_the_back_off_doubles_up_to_its_cap_and_the_last_attempt_parks(): void
    {
        $policy = new FailurePolicy(maxAttempts: 4, backoffSeconds: 30, maxBackoffSeconds: 100);

        self::assertSame([30, 60, 100, 100], array_map($policy->delayAfter(...), [1, 2, 3, 4]));
        self::assertFalse($policy->parksAfter(3));
        self::assertTrue($policy->parksAfter(4));
        self::assertSame(0, new FailurePolicy(backoffSeconds: 0)->delayAfter(9));
    }

    public function test_it_reads_the_failures_config_with_defaults(): void
    {
        $policy = $this->resolve(FailurePolicy::class);
        self::assertSame([5, 30, 600], [$policy->maxAttempts, $policy->backoffSeconds, $policy->maxBackoffSeconds]);

        $this->application()['config']->set('billing.failures', ['max_attempts' => '2']);
        $policy = $this->resolve(FailurePolicy::class);
        self::assertSame([2, 30, 600], [$policy->maxAttempts, $policy->backoffSeconds, $policy->maxBackoffSeconds]);
    }

    public function test_it_refuses_a_policy_that_never_attempts(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FailurePolicy(maxAttempts: 0);
    }
}
