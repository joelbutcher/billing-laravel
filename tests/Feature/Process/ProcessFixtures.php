<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DateTimeImmutable;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Laravel\Process\SagaFactory;

/**
 * Builds a settlement saga that has handled its order's placement, so it holds mid-flow state and
 * a reaction of two effects: the SetPaymentDeadline command and the deadline it schedules.
 */
trait ProcessFixtures
{
    protected static function settlementKey(string $order = 'ord-1', string $tenant = 'tenant-1', string $correlation = 'corr-1'): ProcessStateKey
    {
        return new ProcessStateKey(
            OrderSettlementProcess::type(),
            TenantId::fromString($tenant),
            CorrelationId::fromString($correlation),
            $order,
        );
    }

    protected static function placement(ProcessStateKey $key, string $eventId = 'evt-placed'): Message
    {
        $order = OrderId::fromString($key->scope->unwrap());

        return new Message(new OrderPlaced(new OrderTotals(Money::of('100.00', 'GBP'), []), Instant::of(1_800_000_000)), [
            Header::EVENT_ID => $eventId,
            Header::AGGREGATE_ROOT_ID => $order,
            Header::TIME_OF_RECORDING => new DateTimeImmutable('@1800000000')->format(Header::TIME_OF_RECORDING_FORMAT),
            MessageHeaders::TENANT_ID => $key->tenant->toString(),
            MessageHeaders::CORRELATION_ID => $key->correlation->toString(),
        ]);
    }

    protected static function placedSettlement(SagaFactory $sagas, ProcessStateKey $key, string $eventId = 'evt-placed'): ProcessManager
    {
        $process = $sagas->fresh($key->type);
        $message = self::placement($key, $eventId);
        $order = OrderId::fromString($key->scope->unwrap());
        $request = FactRequest::availableBalance($order);

        $process->handle(new ProcessInput($key, $message, ProcessFacts::forBalances(
            $request,
            new AvailableBalance($order, CustomerBalanceId::fromString('balance-cus-1'), Money::zero('GBP')),
        )));

        return $process;
    }
}
