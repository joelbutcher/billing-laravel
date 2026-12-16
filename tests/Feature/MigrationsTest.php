<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JoelButcher\Billing\Laravel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MigrationsTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function tables(): iterable
    {
        foreach ([
            'billing_events',
            'billing_message_outbox',
            'billing_processes',
            'billing_process_effects',
            'billing_deadlines',
            'billing_idempotency_keys',
            'billing_projected_messages',
            'billing_webhooks',
            'billing_gateway_references',
            'billing_orders',
            'billing_order_lines',
            'billing_payments',
            'billing_allocations',
            'billing_allocation_sources',
            'billing_customer_balances',
            'billing_ledger_entries',
            'billing_ledger_lines',
            'billing_shortfall_settling_balances',
            'billing_balance_withdrawals',
            'billing_lender_advances',
            'billing_refunds',
        ] as $table) {
            yield $table => [$table];
        }
    }

    #[DataProvider('tables')]
    public function test_every_table_carries_the_tenant(string $table): void
    {
        self::assertTrue(Schema::hasTable($table), "{$table} does not exist.");
        self::assertTrue(Schema::hasColumn($table, 'tenant_id'), "{$table} has no tenant_id column.");
    }

    public function test_a_stream_version_cannot_be_written_twice(): void
    {
        DB::table('billing_events')->insert($this->event('evt-1', version: 1));

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('billing_events')->insert($this->event('evt-2', version: 1));
    }

    public function test_an_effect_key_cannot_be_stored_twice(): void
    {
        DB::table('billing_process_effects')->insert($this->effect(ordinal: 0));

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('billing_process_effects')->insert($this->effect(ordinal: 1));
    }

    public function test_an_idempotency_key_cannot_be_claimed_twice(): void
    {
        DB::table('billing_idempotency_keys')->insert($this->claim());

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('billing_idempotency_keys')->insert($this->claim());
    }

    /**
     * @return array<string, int|string|null>
     */
    private function event(string $eventId, int $version): array
    {
        return [
            'event_id' => $eventId,
            'aggregate_root_id' => 'order-1',
            'version' => $version,
            'payload' => '{}',
            'tenant_id' => 'single-tenant',
            'correlation_id' => 'corr-1',
            'recorded_at' => '2026-10-27 12:00:00',
        ];
    }

    /**
     * @return array<string, int|string|null>
     */
    private function effect(int $ordinal): array
    {
        return [
            'effect_key' => 'order_settlement:corr-1:evt-1:0',
            'process_key' => 'order_settlement:single-tenant:corr-1',
            'tenant_id' => 'single-tenant',
            'correlation_id' => 'corr-1',
            'ordinal' => $ordinal,
            'kind' => 'command',
            'effect_class' => 'SetPaymentDeadline',
            'effect' => 'serialized',
            'created_at' => '2026-10-27 12:00:00',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function claim(): array
    {
        return [
            'key' => 'acme:evt_1',
            'tenant_id' => 'single-tenant',
            'claimed_at' => '2026-10-27 12:00:00',
        ];
    }
}
