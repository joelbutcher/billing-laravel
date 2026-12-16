<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Context;

use DomainException;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenancyMode;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\EventSourcing\ContextualTenantDecorator;
use JoelButcher\Billing\Laravel\EventSourcing\CorrelationDecorator;
use JoelButcher\Billing\Laravel\Exceptions\InvalidTenancyMode;
use JoelButcher\Billing\Laravel\Exceptions\MissingCorrelationContext;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use JoelButcher\Billing\Laravel\Tests\TestCase;
use stdClass;

final class ContextTest extends TestCase
{
    public function test_single_tenant_mode_answers_the_single_tenant_when_nothing_is_set(): void
    {
        self::assertTrue(new TenantContext(TenancyMode::Single)->current()->equals(TenantId::single()));
    }

    public function test_within_restores_the_previous_tenant_even_when_the_work_throws(): void
    {
        $context = new TenantContext(TenancyMode::Multi);
        $outer = TenantId::fromString('tenant-1');

        $context->within($outer, static function () use ($context, $outer): void {
            try {
                $context->within(TenantId::fromString('tenant-2'), static function (): never {
                    throw new DomainException('the work failed');
                });
            } catch (DomainException) {
            }

            self::assertTrue($context->current()->equals($outer));
        });

        $this->expectException(MissingTenantContext::class);

        $context->current();
    }

    public function test_within_returns_what_the_work_returns(): void
    {
        $context = new TenantContext(TenancyMode::Multi);

        self::assertSame('done', $context->within(TenantId::fromString('tenant-1'), static fn (): string => 'done'));
    }

    public function test_two_runs_handled_back_to_back_stamp_their_own_tenant(): void
    {
        $context = $this->resolve(TenantContext::class);
        $decorator = $this->resolve(ContextualTenantDecorator::class);

        $first = $context->within(
            TenantId::fromString('tenant-1'),
            static fn (): Message => $decorator->decorate(new Message(new stdClass)),
        );
        $second = $context->within(
            TenantId::fromString('tenant-2'),
            static fn (): Message => $decorator->decorate(new Message(new stdClass)),
        );

        self::assertSame('tenant-1', $first->header(MessageHeaders::TENANT_ID));
        self::assertSame('tenant-2', $second->header(MessageHeaders::TENANT_ID));
    }

    public function test_multi_tenant_mode_refuses_a_message_with_no_tenant_context(): void
    {
        $decorator = new ContextualTenantDecorator(new TenantContext(TenancyMode::Multi));

        $this->expectException(MissingTenantContext::class);

        $decorator->decorate(new Message(new stdClass));
    }

    public function test_an_unknown_tenancy_mode_is_refused(): void
    {
        $this->expectException(InvalidTenancyMode::class);
        $this->expectExceptionMessage('"several"');

        TenancyMode::fromConfig('several');
    }

    public function test_correlation_within_restores_the_previous_correlation(): void
    {
        $context = $this->resolve(CorrelationContext::class);
        $outer = CorrelationId::fromString('corr-1');

        $context->within($outer, static function () use ($context, $outer): void {
            $context->within(CorrelationId::fromString('corr-2'), static fn (): null => null);

            self::assertTrue($context->current()->equals($outer));
        });

        $this->expectException(MissingCorrelationContext::class);

        $context->current();
    }

    public function test_begin_seeds_a_correlation_once_and_keeps_it(): void
    {
        $context = $this->resolve(CorrelationContext::class);

        $first = $context->begin();

        self::assertTrue($context->begin()->equals($first));
        self::assertTrue($context->current()->equals($first));
        self::assertSame(26, strlen($first->toString()));
    }

    public function test_the_correlation_decorator_stamps_only_an_unstamped_message(): void
    {
        $context = $this->resolve(CorrelationContext::class);
        $decorator = $this->resolve(CorrelationDecorator::class);

        [$fresh, $stamped] = $context->within(
            CorrelationId::fromString('corr-1'),
            static fn (): array => [
                $decorator->decorate(new Message(new stdClass)),
                $decorator->decorate(new Message(new stdClass, [MessageHeaders::CORRELATION_ID => 'corr-0'])),
            ],
        );

        self::assertSame('corr-1', $fresh->header(MessageHeaders::CORRELATION_ID));
        self::assertSame('corr-0', $stamped->header(MessageHeaders::CORRELATION_ID));
    }

    public function test_the_correlation_decorator_refuses_a_message_with_no_correlation_context(): void
    {
        $decorator = $this->resolve(CorrelationDecorator::class);

        $this->expectException(MissingCorrelationContext::class);

        $decorator->decorate(new Message(new stdClass));
    }
}
