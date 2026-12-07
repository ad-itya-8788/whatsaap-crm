<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('connection_id');
            $table->string('phone_number_id', 32);
            $table->string('event_type', 16);
            $table->string('status', 16);
            $table->string('message_id', 255)->nullable();
            $table->timestamp('created_at')->index();
            $table->timestamp('processed_at')->nullable();
            $table->index(['owner_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_webhook_events');
    }
};
