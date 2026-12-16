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
        Schema::create('billing_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id')->unique();
            $table->string('aggregate_root_id');
            $table->unsignedInteger('version');
            $table->json('payload');
            $table->string('tenant_id')->index();
            $table->string('correlation_id')->nullable();
            $table->timestamp('recorded_at', 6);

            // Two writers cannot both append version N to one stream. The stream id is written as
            // `{length}:{tenant}:{id}` by TenantScopedIdEncoder, so each tenant's stream is its own.
            $table->unique(['aggregate_root_id', 'version']);
            $table->index(['tenant_id', 'id']);
        });

        // EventSauce's IlluminateOutboxRepository reads and writes id, payload and consumed. It
        // inserts the payload alone, so the tenant is nullable here and copied from the message's
        // header by whoever writes the row.
        Schema::create('billing_message_outbox', function (Blueprint $table): void {
            $table->id();
            $table->boolean('consumed')->default(false);
            $table->json('payload');
            $table->string('tenant_id')->nullable()->index();
            // The stream the message belongs to, hashed: a parked message holds back only the later
            // messages of its own stream.
            $table->string('stream', 64)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            // Not retried before this moment: the back-off after a failed attempt.
            $table->timestamp('available_at')->nullable();
            // Retried no more until an operator acts on it.
            $table->timestamp('parked_at')->nullable();

            $table->index(['consumed', 'id']);
            $table->index(['stream', 'consumed', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_message_outbox');
        Schema::dropIfExists('billing_events');
    }
};
