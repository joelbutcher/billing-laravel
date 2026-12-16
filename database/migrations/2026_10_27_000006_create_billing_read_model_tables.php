<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The read models the projectors keep. Every amount is an integer in the currency's minor units,
 * next to the currency it is in. Stream ids are the consumer's own strings, and two tenants may
 * reuse one, so every key starts with `tenant_id`.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        $connection = config('billing.database.connection');

        return is_string($connection) ? $connection : null;
    }

    public function up(): void
    {
        Schema::create('billing_orders', function (Blueprint $table): void {
            $table->string('order_id');
            $table->string('customer_id')->index();
            $table->string('currency', 3);
            $table->string('status');
            $table->bigInteger('amount_due')->default(0);
            $table->bigInteger('amount_allocated')->default(0);
            // Everything the order has been funded, and the part of it given back since.
            $table->bigInteger('amount_funded')->default(0);
            $table->bigInteger('amount_refunded')->default(0);
            $table->timestamp('payment_deadline_at', 6)->nullable();
            $table->timestamp('placed_at', 6)->nullable();
            $table->string('tenant_id')->index();

            $table->primary(['tenant_id', 'order_id']);
        });

        Schema::create('billing_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->string('order_id');
            $table->string('line_id');
            $table->string('description');
            $table->unsignedInteger('quantity');
            $table->string('currency', 3);
            $table->bigInteger('unit_price');
            $table->string('tax_code')->nullable();
            $table->bigInteger('tax_amount');
            $table->bigInteger('net');
            $table->bigInteger('gross');
            // The order and line a corrective document's credit line gives back.
            $table->string('credits_order_id')->nullable();
            $table->string('credits_line_id')->nullable();
            $table->string('tenant_id')->index();

            $table->unique(['tenant_id', 'order_id', 'line_id']);
        });

        Schema::create('billing_payments', function (Blueprint $table): void {
            $table->string('payment_id');
            $table->string('order_id')->nullable()->index();
            $table->string('provider');
            $table->string('family');
            $table->string('status');
            // The state a dispute was opened from, which a won dispute returns the payment to.
            $table->string('disputed_from')->nullable();
            $table->string('currency', 3);
            $table->bigInteger('amount');
            // A capture asked of the provider and not yet reported, or null when none is pending.
            $table->bigInteger('capture_requested')->nullable();
            // The provider's reference for the direct-debit mandate the payment is collected under.
            // Null for a payment with no mandate, or once its mandate is revoked.
            $table->string('mandate_reference')->nullable();
            $table->text('failure_reason')->nullable();
            $table->string('tenant_id')->index();

            $table->primary(['tenant_id', 'payment_id']);
        });

        Schema::create('billing_allocations', function (Blueprint $table): void {
            $table->string('allocation_id');
            $table->string('order_id');
            $table->string('currency', 3);
            $table->bigInteger('obligation');
            $table->bigInteger('allocated')->default(0);
            $table->string('tenant_id')->index();

            $table->primary(['tenant_id', 'allocation_id']);
            $table->unique(['tenant_id', 'order_id']);
        });

        Schema::create('billing_allocation_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('allocation_id');
            $table->string('source_key');
            $table->string('currency', 3);
            $table->bigInteger('allocated')->default(0);
            $table->string('tenant_id')->index();

            $table->unique(['tenant_id', 'allocation_id', 'source_key']);
        });

        Schema::create('billing_customer_balances', function (Blueprint $table): void {
            $table->id();
            $table->string('balance_id');
            $table->string('customer_id')->nullable()->index();
            $table->string('currency', 3);
            $table->bigInteger('available')->default(0);
            $table->string('tenant_id')->index();

            $table->unique(['tenant_id', 'balance_id', 'currency']);
        });

        Schema::create('billing_ledger_entries', function (Blueprint $table): void {
            $table->string('entry_id');
            $table->string('ledger_id')->index();
            $table->string('source');
            $table->timestamp('posted_at', 6);
            $table->string('tenant_id')->index();

            $table->primary(['tenant_id', 'entry_id']);
        });

        Schema::create('billing_ledger_lines', function (Blueprint $table): void {
            $table->id();
            $table->string('entry_id')->index();
            $table->string('account');
            $table->string('side');
            $table->string('currency', 3);
            $table->bigInteger('amount');
            $table->string('tenant_id')->index();
        });

        Schema::create('billing_refunds', function (Blueprint $table): void {
            $table->string('refund_id');
            $table->string('payment_id');
            // The order the refunded payment funded, when the payment was projected first.
            $table->string('order_id')->nullable()->index();
            // The order line the refund reverses, when it reverses one.
            $table->string('line_id')->nullable();
            $table->string('currency', 3);
            $table->bigInteger('amount');
            $table->string('route');
            $table->string('state');
            $table->text('failure_reason')->nullable();
            $table->timestamp('requested_at', 6);
            $table->timestamp('settled_at', 6)->nullable();
            $table->string('tenant_id')->index();

            $table->primary(['tenant_id', 'refund_id']);
            $table->index(['tenant_id', 'payment_id']);
        });

        // A row means new credit on the balance pays the orders it owes for before it can be spent.
        Schema::create('billing_shortfall_settling_balances', function (Blueprint $table): void {
            $table->string('balance_id');
            $table->string('tenant_id')->index();

            $table->primary(['tenant_id', 'balance_id']);
        });

        Schema::create('billing_balance_withdrawals', function (Blueprint $table): void {
            $table->string('withdrawal_id');
            $table->string('balance_id');
            $table->string('currency', 3);
            $table->bigInteger('amount');
            $table->string('state');
            $table->text('failure_reason')->nullable();
            $table->string('tenant_id')->index();

            $table->primary(['tenant_id', 'balance_id', 'withdrawal_id']);
        });

        Schema::create('billing_lender_advances', function (Blueprint $table): void {
            $table->string('advance_id');
            $table->string('lender');
            // The lender's own reference for the advance.
            $table->string('reference');
            $table->json('order_ids');
            $table->string('currency', 3);
            $table->bigInteger('amount');
            // What has gone back to the lender out of the advance, and the part of it that undid a sale.
            $table->bigInteger('returned')->default(0);
            $table->bigInteger('refunded')->default(0);
            // Commission stated by the lender, less what it has taken back.
            $table->bigInteger('commission')->default(0);
            $table->timestamp('funded_at', 6);
            $table->timestamp('ended_early_at', 6)->nullable();
            $table->string('ending_reason')->nullable();
            $table->string('tenant_id')->index();

            $table->primary(['tenant_id', 'advance_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_lender_advances');
        Schema::dropIfExists('billing_balance_withdrawals');
        Schema::dropIfExists('billing_shortfall_settling_balances');
        Schema::dropIfExists('billing_refunds');
        Schema::dropIfExists('billing_ledger_lines');
        Schema::dropIfExists('billing_ledger_entries');
        Schema::dropIfExists('billing_customer_balances');
        Schema::dropIfExists('billing_allocation_sources');
        Schema::dropIfExists('billing_allocations');
        Schema::dropIfExists('billing_payments');
        Schema::dropIfExists('billing_order_lines');
        Schema::dropIfExists('billing_orders');
    }
};
