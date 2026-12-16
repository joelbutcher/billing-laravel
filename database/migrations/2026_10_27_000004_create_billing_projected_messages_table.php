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
        // A projector or reactor claims each message here before acting on it, so a redelivered
        // message is acted on once.
        Schema::create('billing_projected_messages', function (Blueprint $table): void {
            $table->string('projector');
            $table->string('event_id');
            $table->string('tenant_id')->index();

            $table->primary(['tenant_id', 'projector', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_projected_messages');
    }
};
