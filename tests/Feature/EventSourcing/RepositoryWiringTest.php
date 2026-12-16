<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EventSourcing;

use Brick\Money\Currency;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\UnableToPersistMessages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JoelButcher\Billing\Contracts\Allocation\AllocationRepository;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceRepository;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceRepository;
use JoelButcher\Billing\Contracts\Financing\LenderStatementRepository;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementRepository;
use JoelButcher\Billing\Contracts\Ledger\LedgerRepository;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsRepository;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
use JoelButcher\Billing\Contracts\Refunds\RefundRepository;
use JoelButcher\Billing\Contracts\Settlement\SettlementRepository;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RepositoryWiringTest extends TestCase
{
    public function test_a_persisted_event_is_stored_with_every_header_the_sagas_need(): void
    {
        $this->persistDraftedOrder('ord-1');

        $row = DB::table('billing_events')->first();
        self::assertNotNull($row);

        $payload = json_decode(self::string($row->payload), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['headers']);
        $headers = $payload['headers'];

        self::assertArrayHasKey(Header::EVENT_ID, $headers);
        self::assertArrayHasKey(Header::TIME_OF_RECORDING, $headers);
        self::assertSame('tenant-1', $headers[MessageHeaders::TENANT_ID]);
        self::assertSame('corr-1', $headers[MessageHeaders::CORRELATION_ID]);

        self::assertSame('tenant-1', $row->tenant_id);
        self::assertSame('corr-1', $row->correlation_id);
        self::assertSame($headers[Header::EVENT_ID], $row->event_id);
        self::assertSame('8:tenant-1:ord-1', $row->aggregate_root_id);
        self::assertNotNull($row->recorded_at);
    }

    public function test_the_outbox_row_carries_the_message_s_tenant(): void
    {
        $this->persistDraftedOrder('ord-2');

        self::assertSame(1, DB::table('billing_message_outbox')->count());
        self::assertSame('tenant-1', DB::table('billing_message_outbox')->value('tenant_id'));
    }

    public function test_the_event_and_its_outbox_row_commit_together(): void
    {
        Schema::rename('billing_message_outbox', 'billing_message_outbox_unavailable');

        try {
            $this->persistDraftedOrder('ord-3');
            self::fail('Persisting without an outbox table should have failed.');
        } catch (UnableToPersistMessages) {
            // expected
        }

        self::assertSame(0, DB::table('billing_events')->count());
    }

    /**
     * @param  class-string  $contract
     */
    #[DataProvider('contracts')]
    public function test_every_repository_is_bound(string $contract): void
    {
        $repository = $this->resolve($contract);

        self::assertInstanceOf(EventSourcedAggregateRootRepository::class, $repository);
        self::assertSame($repository, $this->resolve($contract));
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function contracts(): iterable
    {
        yield 'orders' => [OrderRepository::class];
        yield 'payments' => [PaymentRepository::class];
        yield 'refunds' => [RefundRepository::class];
        yield 'allocations' => [AllocationRepository::class];
        yield 'customer balances' => [CustomerBalanceRepository::class];
        yield 'ledgers' => [LedgerRepository::class];
        yield 'agency placements' => [AgencyPlacementRepository::class];
        yield 'principal terms' => [PrincipalTermsRepository::class];
        yield 'lender advances' => [LenderAdvanceRepository::class];
        yield 'lender statements' => [LenderStatementRepository::class];
        yield 'settlements' => [SettlementRepository::class];
    }

    private function persistDraftedOrder(string $orderId): void
    {
        $orders = $this->resolve(OrderRepository::class);

        $this->resolve(TenantContext::class)->within(
            TenantId::fromString('tenant-1'),
            fn () => $this->resolve(CorrelationContext::class)->within(
                CorrelationId::fromString('corr-1'),
                static fn () => $orders->persist(Order::draft(new DraftOrder(
                    OrderId::fromString($orderId),
                    CustomerId::fromString('cus-1'),
                    OrderOrigin::Checkout,
                    Currency::of('GBP'),
                ))),
            ),
        );
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : self::fail('Expected a string column.');
    }
}
