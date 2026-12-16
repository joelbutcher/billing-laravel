<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EventSourcing;

use Brick\Money\Currency;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderDrafted;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\EventSourcing\TenantScopedIdEncoder;
use JoelButcher\Billing\Laravel\Exceptions\MissingTenantContext;
use JoelButcher\Billing\Laravel\Tests\Feature\Delivery\MultiTenant;
use JoelButcher\Billing\Laravel\Tests\TestCase;
use Psl\Vec;

final class TenantScopedStreamsTest extends TestCase
{
    use MultiTenant;

    public function test_the_same_order_id_in_two_tenants_is_two_independent_streams(): void
    {
        $this->draftAs('tenant-a', 'ord-1', 'cus-a');
        $this->draftAs('tenant-b', 'ord-1', 'cus-b');

        self::assertSame(2, DB::table('billing_events')->count());
        self::assertSame([1, 1], Vec\map(DB::table('billing_events')->orderBy('id')->pluck('version')->all(), static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0));

        $a = $this->streamAs('tenant-a', 'ord-1');
        $b = $this->streamAs('tenant-b', 'ord-1');

        self::assertCount(1, $a);
        self::assertCount(1, $b);
        self::assertSame('cus-a', self::drafted($a[0])->customerId->value);
        self::assertSame('cus-b', self::drafted($b[0])->customerId->value);
        self::assertSame('tenant-a', $a[0]->header(MessageHeaders::TENANT_ID));
        self::assertSame('tenant-b', $b[0]->header(MessageHeaders::TENANT_ID));
    }

    public function test_a_tenant_never_sees_another_tenant_s_events(): void
    {
        $this->draftAs('tenant-a', 'ord-1', 'cus-a');

        self::assertSame([], $this->streamAs('tenant-b', 'ord-1'));
        self::assertCount(1, $this->streamAs('tenant-a', 'ord-1'));
    }

    public function test_a_stream_cannot_be_read_outside_any_tenant(): void
    {
        $this->draftAs('tenant-a', 'ord-1', 'cus-a');

        $this->expectException(MissingTenantContext::class);

        iterator_to_array($this->resolve(MessageRepository::class)->retrieveAll(OrderId::fromString('ord-1')), false);
    }

    public function test_the_stored_names_and_payload_keep_the_bare_stream_id(): void
    {
        $this->draftAs('tenant-a', 'ord-1', 'cus-a');

        $row = DB::table('billing_events')->first();
        self::assertNotNull($row);
        self::assertIsString($row->payload);
        self::assertSame('8:tenant-a:ord-1', $row->aggregate_root_id);
        self::assertSame('tenant-a', $row->tenant_id);

        $stored = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($stored);
        self::assertIsArray($stored['headers']);
        self::assertSame('ord-1', $stored['headers'][Header::AGGREGATE_ROOT_ID]);
        self::assertSame('billing.order', $stored['headers'][Header::AGGREGATE_ROOT_TYPE]);
        self::assertSame('billing.order_id', $stored['headers'][Header::AGGREGATE_ROOT_ID_TYPE]);
        self::assertSame('billing.order.drafted', $stored['headers'][Header::EVENT_TYPE]);
        self::assertSame(['customer_id', 'origin', 'currency'], array_keys(self::array($stored['payload'])));
    }

    public function test_the_tenant_prefix_is_length_delimited(): void
    {
        $encoder = new TenantScopedIdEncoder($this->resolve(TenantContext::class));

        // A tenant whose name contains the separator cannot forge another tenant's stream key.
        self::assertSame('3:a:b:c', TenantScopedIdEncoder::for(TenantId::fromString('a:b'), 'c'));
        self::assertSame('1:a:b:c', TenantScopedIdEncoder::for(TenantId::fromString('a'), 'b:c'));
        self::assertSame('8:tenant-a:ord-1', $this->resolve(TenantContext::class)->within(
            TenantId::fromString('tenant-a'),
            static fn (): mixed => $encoder->encodeId(OrderId::fromString('ord-1')),
        ));
    }

    private function draftAs(string $tenant, string $orderId, string $customerId): void
    {
        $orders = $this->resolve(OrderRepository::class);

        $this->resolve(TenantContext::class)->within(
            TenantId::fromString($tenant),
            fn () => $this->resolve(CorrelationContext::class)->within(
                CorrelationId::fromString('corr-'.$tenant),
                static fn () => $orders->persist(Order::draft(new DraftOrder(
                    OrderId::fromString($orderId),
                    CustomerId::fromString($customerId),
                    OrderOrigin::Checkout,
                    Currency::of('GBP'),
                ))),
            ),
        );
    }

    /**
     * @return list<Message>
     */
    private function streamAs(string $tenant, string $orderId): array
    {
        return $this->resolve(TenantContext::class)->within(
            TenantId::fromString($tenant),
            fn (): array => iterator_to_array($this->resolve(MessageRepository::class)->retrieveAll(OrderId::fromString($orderId)), false),
        );
    }

    private static function drafted(Message $message): OrderDrafted
    {
        $event = $message->payload();

        return $event instanceof OrderDrafted ? $event : self::fail('Expected an billing.order.drafted event.');
    }

    /**
     * @return array<mixed>
     */
    private static function array(mixed $value): array
    {
        return is_array($value) ? $value : self::fail('Expected an array.');
    }
}
