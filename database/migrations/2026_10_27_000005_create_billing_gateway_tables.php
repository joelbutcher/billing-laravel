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
        // A log of every delivery, so one provider event id appears once per delivery.
        Schema::create('billing_webhooks', function (Blueprint $table): void {
            $table->id();
            $table->string('provider');
            $table->string('event_id');
            $table->string('type');
            $table->json('payload');
            // Null until the webhook is matched to something the adapter knows.
            $table->string('tenant_id')->nullable()->index();
            $table->string('status');
            $table->text('error')->nullable();
            $table->timestamp('received_at');

            $table->index(['provider', 'event_id']);
        });

        // Maps a provider's reference back to the stream it belongs to.
        Schema::create('billing_gateway_references', function (Blueprint $table): void {
            $table->string('provider');
            $table->string('kind');
            $table->string('reference');
            $table->string('aggregate_root_id');
            $table->string('tenant_id')->index();

            $table->primary(['provider', 'kind', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_gateway_references');
        Schema::dropIfExists('billing_webhooks');
    }
};
