<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        $connection = config('billing.database.connection');

        return is_string($connection) ? $connection : null;
    }

    public function up(): void
    {
        Schema::create('billing_deadlines', function (Blueprint $table): void {
            // Scheduling an existing id replaces it.
            $table->string('deadline_id')->primary();
            // Where the firing is delivered: the process that asked for it.
            $table->string('process_type');
            $table->string('tenant_id')->index();
            $table->string('correlation_id');
            $table->string('process_scope')->nullable();
            $table->timestamp('fires_at')->index();
            // The instant the saga asked for, to the nanosecond, as the core's payload encoding.
            // `fires_at` is what due deadlines are found by; this is what the firing carries.
            $table->json('firing')->nullable();
            // Claimed by setting it, so two workers cannot both fire one deadline.
            $table->timestamp('fired_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });

        Schema::create('billing_idempotency_keys', function (Blueprint $table): void {
            // The atomic claim lives on this constraint. Keys are global: a provider's event id
            // is unique to the provider, not to a tenant.
            $table->string('key')->primary();
            $table->string('tenant_id')->index();
            $table->timestamp('claimed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_idempotency_keys');
        Schema::dropIfExists('billing_deadlines');
    }
};
