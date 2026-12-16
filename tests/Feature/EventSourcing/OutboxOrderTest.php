<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EventSourcing;

use EventSauce\MessageOutbox\IlluminateOutbox\IlluminateOutboxRepository;
use EventSauce\MessageOutbox\OutboxRepository;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Laravel\EventSourcing\TenantStampedOutboxRepository;
use JoelButcher\Billing\Laravel\Tests\Feature\Projections\ProjectionTestCase;

final class OutboxOrderTest extends ProjectionTestCase
{
    public function test_a_batch_is_read_in_the_order_the_messages_were_recorded(): void
    {
        $this->placeOrder('ord-1');

        $rows = DB::table('billing_message_outbox')->orderBy('id')->get()->all();
        self::assertCount(3, $rows);
        $recorded = DB::table('billing_message_outbox')->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : self::fail('Outbox ids are integers.'))->all();

        // Rewrite the rows so the latest recorded sits first in the table, as it does on PostgreSQL
        // once consumed rows are cleaned up and their space is reused.
        DB::table('billing_message_outbox')->delete();

        foreach (array_reverse($rows) as $row) {
            DB::table('billing_message_outbox')->insert((array) $row);
        }

        $outbox = $this->resolve(OutboxRepository::class);
        self::assertInstanceOf(TenantStampedOutboxRepository::class, $outbox);
        $read = [];

        foreach ($outbox->retrieveBatch(10) as $message) {
            $read[] = $message->header(IlluminateOutboxRepository::ILLUMINATE_OUTBOX_MESSAGE_ID);
        }

        self::assertSame($recorded, $read);
    }
}
