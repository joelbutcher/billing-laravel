<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Commands;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Header;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;
use JoelButcher\Billing\Laravel\EventSourcing\TenantScopedIdEncoder;
use JoelButcher\Billing\Laravel\Tests\TestCase;

/**
 * Dispatches commands through the bound CommandBus and reads back what the event store recorded.
 *
 * The relay job is faked, so only what each command itself records is stored: nothing is relayed
 * to the sagas, and no effect they decide is applied.
 */
abstract class CommandTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([RelayMessages::class]);
    }

    protected function dispatch(AggregateRootId $target, object ...$commands): void
    {
        foreach ($commands as $command) {
            $this->send(AddressedCommand::of($target, $command));
        }
    }

    protected function send(AddressedCommand $command): void
    {
        $bus = $this->resolve(CommandBus::class);

        $this->resolve(CorrelationContext::class)->within(
            CorrelationId::fromString('corr-1'),
            static fn () => $bus->dispatch($command),
        );
    }

    /**
     * The serialized event names recorded so far, in the order they were stored.
     *
     * @return list<string>
     */
    protected function recordedEvents(?string $stream = null): array
    {
        $names = [];

        foreach ($this->storedPayloads($stream) as $payload) {
            $headers = $payload['headers'] ?? null;
            self::assertIsArray($headers);
            $type = $headers[Header::EVENT_TYPE] ?? null;
            self::assertIsString($type);
            $names[] = $type;
        }

        return $names;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    protected function storedPayloads(?string $stream = null): array
    {
        $query = DB::table('billing_events')->orderBy('id');

        if ($stream !== null) {
            $query->where('aggregate_root_id', TenantScopedIdEncoder::for($this->resolve(TenantContext::class)->current(), $stream));
        }

        $payloads = [];

        foreach ($query->pluck('payload') as $raw) {
            self::assertIsString($raw);
            $payload = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    protected static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    protected static function at(int $second): Instant
    {
        return Instant::of(1_800_000_000 + $second);
    }

    protected static function ref(string $provider, string $type, string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString($provider), $type, $id);
    }
}
