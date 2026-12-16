<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use EventSauce\EventSourcing\Header;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Laravel\Exceptions\UnprojectableMessage;
use JoelButcher\Billing\Laravel\Projections\Models\BillingAllocation;
use JoelButcher\Billing\Laravel\Projections\ProjectionRunner;
use JoelButcher\Billing\Laravel\Projections\Projector;

final class ProjectionRunnerTest extends ProjectionTestCase
{
    public function test_a_redelivered_message_is_projected_once(): void
    {
        $order = $this->placeOrder('ord-1');
        $allocation = $this->allocate($order, '100.00', '40.00');
        $runner = $this->resolve(ProjectionRunner::class);

        $messages = $this->stream($allocation);
        self::assertInstanceOf(AllocationRecorded::class, $messages[1]->payload());

        $runner->project($messages[0]);
        $runner->project($messages[1]);
        // The relay crashed before marking the message consumed, and delivers it again.
        $runner->project($messages[1]);

        self::assertSame(4_000, BillingAllocation::query()->where('allocation_id', $allocation->toString())->value('allocated'));
    }

    public function test_each_projector_claims_the_message_for_itself(): void
    {
        $order = $this->placeOrder('ord-2');
        $this->project($order);

        $eventId = $this->stream($order)[0]->header(Header::EVENT_ID);

        self::assertSame(
            ['orders'],
            DB::table('billing_projected_messages')->where('event_id', $eventId)->pluck('projector')->all(),
        );
    }

    public function test_the_projectors_are_registered_as_a_tagged_list(): void
    {
        $names = [];

        foreach ($this->application()->tagged('billing.projectors') as $projector) {
            self::assertInstanceOf(Projector::class, $projector);
            $names[] = $projector->name();
        }

        sort($names);

        self::assertSame(['allocations', 'customer_balances', 'ledger', 'lender_advances', 'orders', 'payments', 'refunds'], $names);
    }

    public function test_a_message_without_an_event_id_is_refused(): void
    {
        $order = $this->placeOrder('ord-3');
        $message = $this->stream($order)[0]->withHeader(Header::EVENT_ID, null);

        $this->expectException(UnprojectableMessage::class);
        $this->expectExceptionMessage(Header::EVENT_ID);

        $this->resolve(ProjectionRunner::class)->project($message);
    }
}
