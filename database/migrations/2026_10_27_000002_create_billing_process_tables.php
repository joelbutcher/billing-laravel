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
        Schema::create('billing_processes', function (Blueprint $table): void {
            $table->string('process_key')->primary();
            $table->string('process_type');
            $table->string('tenant_id')->index();
            $table->string('correlation_id');
            $table->string('scope')->nullable();
            // The compare-and-set column: a save succeeds only against the version it read.
            $table->unsignedInteger('version');
            $table->json('state');
            $table->boolean('is_complete')->default(false);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // Workflow-wide routing finds every instance of a type in one workflow.
            $table->index(['process_type', 'tenant_id', 'correlation_id']);
        });

        Schema::create('billing_process_effects', function (Blueprint $table): void {
            // Insertion order is decision order.
            $table->id();
            // Absorbs a reaction that is committed twice after a crash.
            $table->string('effect_key')->unique();
            $table->string('process_key');
            $table->string('tenant_id')->index();
            $table->string('correlation_id');
            $table->unsignedInteger('ordinal');
            $table->string('kind');
            $table->string('effect_class');
            $table->string('target')->nullable();
            $table->string('causation')->nullable();
            $table->longText('effect');
            $table->timestamp('created_at');
            $table->timestamp('applied_at')->nullable();
            // Why the aggregate refused the command, when it did. The row is done either way.
            $table->text('refusal')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            // Not retried before this moment: the back-off after a failed attempt.
            $table->timestamp('available_at')->nullable();
            // Retried no more until an operator acts on it.
            $table->timestamp('parked_at')->nullable();

            // The drain, across every tenant and for one tenant at a time.
            $table->index(['applied_at', 'id']);
            $table->index(['tenant_id', 'applied_at', 'id']);
            // The oldest pending effect of each process.
            $table->index(['process_key', 'applied_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_process_effects');
        Schema::dropIfExists('billing_processes');
    }
};
