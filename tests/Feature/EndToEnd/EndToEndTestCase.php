<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use Illuminate\Support\Facades\Bus;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;
use JoelButcher\Billing\Laravel\Testing\FakeCardProvider;
use JoelButcher\Billing\Laravel\Testing\InteractsWithBilling;
use JoelButcher\Billing\Laravel\Tests\TestCase;
use Psl\Collection\Vector;
use Psl\Vec;
use Psr\Clock\ClockInterface;

/**
 * Drives whole checkouts through the adapter: commands, the relay, the effect drain, the fake card
 * provider's webhooks and a lender's advances. The relay and drain jobs are faked, so settle() runs
 * each flow to rest.
 */
abstract class EndToEndTestCase extends TestCase
{
    use ChecksOut;
    use InteractsWithBilling;

    protected FakeCardProvider $card;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([RelayMessages::class, ApplyEffects::class]);

        $this->card = FakeCardProvider::register($this->application());
    }

    /**
     * Has the lender pay out on an agreement for the orders, as the application hears of it, and settles.
     */
    protected function fundAdvance(string $amount, OrderId ...$orders): LenderAdvanceId
    {
        $advance = LenderAdvanceId::fromString('advance-1');

        $this->onAdvance($advance, new FundLenderAdvance(
            $advance,
            Provider::fromString('acme_lender'),
            new Vector(Vec\values($orders)),
            Money::of($amount, 'GBP'),
            self::lenderRef('advance', 'adv_1'),
            TransactionId::fromString('txn-advance-1'),
            $this->now(),
        ));

        return $advance;
    }

    protected function onAdvance(LenderAdvanceId $advance, object $command): void
    {
        $bus = $this->resolve(CommandBus::class);

        $this->inBillingContext(static fn () => $bus->dispatch(AddressedCommand::of($advance, $command)));
        $this->settle();
    }

    /**
     * @param  non-empty-string  $type
     * @param  non-empty-string  $id
     */
    protected static function lenderRef(string $type, string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('acme_lender'), $type, $id);
    }

    protected function now(): Instant
    {
        return Instants::now($this->resolve(ClockInterface::class));
    }
}
