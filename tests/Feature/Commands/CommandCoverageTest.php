<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Commands;

use Brick\Money\Currency;
use DomainException;
use EventSauce\EventSourcing\Header;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Ordering\Command\CancelOrder;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Command\MarkUnpaid;
use JoelButcher\Billing\Core\Ordering\Command\PlaceOrder;
use JoelButcher\Billing\Core\Payments\Command\RevokeMandate;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;
use JoelButcher\Billing\Laravel\Exceptions\MisaddressedCommand;
use JoelButcher\Billing\Laravel\Exceptions\UnhandledCommand;
use Psl\Str;
use Psl\Vec;
use ReflectionClass;

final class CommandCoverageTest extends CommandTestCase
{
    public function test_every_core_command_has_a_handler(): void
    {
        $commands = self::coreCommands();
        self::assertNotEmpty($commands);

        $handled = [];

        foreach ($this->resolve(CommandBus::class)->handlers() as $handler) {
            foreach ($handler->handles() as $class) {
                $handled[$class] = ($handled[$class] ?? 0) + 1;
            }
        }

        foreach ($commands as $command) {
            self::assertSame(1, $handled[$command] ?? 0, "{$command} must be handled by exactly one handler.");
        }

        self::assertSame([], array_values(array_diff(array_keys($handled), $commands)), 'A handler names a class that is not a core command.');
    }

    public function test_a_target_type_with_no_handler_is_refused_naming_both_classes(): void
    {
        $this->expectException(UnhandledCommand::class);
        $this->expectExceptionMessage(MarkUnpaid::class);
        $this->expectExceptionMessage(LedgerId::class);

        $this->dispatch(LedgerId::fromString('ledger-1'), new MarkUnpaid);
    }

    public function test_a_command_the_target_s_handler_does_not_know_is_refused(): void
    {
        $this->expectException(UnhandledCommand::class);
        $this->expectExceptionMessage(RevokeMandate::class);
        $this->expectExceptionMessage(OrderId::class);

        $this->dispatch(OrderId::fromString('ord-1'), new RevokeMandate);
    }

    public function test_a_creating_command_addressed_to_another_stream_is_refused(): void
    {
        try {
            $this->dispatch(OrderId::fromString('ord-2'), self::draft('ord-1'));
            self::fail('A misaddressed command was accepted.');
        } catch (MisaddressedCommand $e) {
            self::assertStringContainsString('ord-1', $e->getMessage());
            self::assertStringContainsString('ord-2', $e->getMessage());
        }

        self::assertSame(0, DB::table('billing_events')->count());
    }

    public function test_a_dispatch_queues_the_relay(): void
    {
        Bus::fake([RelayMessages::class]);

        $this->dispatch(OrderId::fromString('ord-1'), self::draft('ord-1'));

        Bus::assertDispatchedTimes(RelayMessages::class, 1);
    }

    public function test_a_refused_dispatch_queues_nothing(): void
    {
        $order = OrderId::fromString('ord-1');
        $this->dispatch($order, self::draft('ord-1'), new CancelOrder);
        Bus::fake([RelayMessages::class]);

        try {
            $this->dispatch($order, new PlaceOrder(self::at(0)));
            self::fail('Placing a cancelled order was accepted.');
        } catch (DomainException) {
        }

        Bus::assertNotDispatched(RelayMessages::class);
    }

    public function test_a_caused_command_stamps_its_causation_on_what_it_records(): void
    {
        $order = OrderId::fromString('ord-1');
        $this->dispatch($order, self::draft('ord-1'));

        $this->send(AddressedCommand::causedBy($order, new CancelOrder, 'cause-1'));

        $payloads = $this->storedPayloads();
        self::assertCount(2, $payloads);
        self::assertIsArray($payloads[0]['headers']);
        self::assertIsArray($payloads[1]['headers']);
        self::assertArrayNotHasKey(MessageHeaders::CAUSATION_ID, $payloads[0]['headers']);
        self::assertSame('billing.order.cancelled', $payloads[1]['headers'][Header::EVENT_TYPE]);
        self::assertSame('cause-1', $payloads[1]['headers'][MessageHeaders::CAUSATION_ID]);
    }

    private static function draft(string $orderId): DraftOrder
    {
        return new DraftOrder(OrderId::fromString($orderId), CustomerId::fromString('cus-1'), OrderOrigin::Checkout, Currency::of('GBP'));
    }

    /**
     * Every command class the installed core ships, read from its Core/{Context}/Command directories.
     *
     * @return list<string>
     */
    private static function coreCommands(): array
    {
        $file = (new ReflectionClass(DraftOrder::class))->getFileName();
        self::assertIsString($file);
        $core = dirname($file, 3);

        $paths = glob($core.'/*/Command/*.php');
        self::assertIsArray($paths);

        return Vec\map($paths, static function (string $path) use ($core): string {
            $relative = Str\strip_suffix(Str\strip_prefix($path, $core.'/'), '.php');

            return 'JoelButcher\\Billing\\Core\\'.Str\replace($relative, '/', '\\');
        });
    }
}
