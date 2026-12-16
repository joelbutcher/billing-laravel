<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EventSourcing;

use Brick\Money\Currency;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\MessageRepository;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderDrafted;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class StoredNamesTest extends TestCase
{
    public function test_messages_store_the_frozen_billing_class_names(): void
    {
        $orders = $this->resolve(OrderRepository::class);
        $orderId = OrderId::fromString('ord-1');

        $this->resolve(CorrelationContext::class)->within(
            CorrelationId::fromString('corr-1'),
            static fn () => $orders->persist(Order::draft(new DraftOrder(
                $orderId,
                CustomerId::fromString('cus-1'),
                OrderOrigin::Checkout,
                Currency::of('GBP'),
            ))),
        );

        $payload = json_decode(self::string(DB::table('billing_events')->value('payload')), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['headers']);

        self::assertSame('billing.order', $payload['headers'][Header::AGGREGATE_ROOT_TYPE]);
        self::assertSame('billing.order_id', $payload['headers'][Header::AGGREGATE_ROOT_ID_TYPE]);
        self::assertSame('billing.order.drafted', $payload['headers'][Header::EVENT_TYPE]);

        $messages = iterator_to_array($this->resolve(MessageRepository::class)->retrieveAll($orderId), false);
        self::assertCount(1, $messages);
        self::assertInstanceOf(OrderDrafted::class, $messages[0]->payload());
        self::assertSame('ord-1', $messages[0]->aggregateRootId()?->toString());
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : self::fail('Expected a string column.');
    }
}
