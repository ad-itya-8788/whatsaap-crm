<?php

// Ye file broadcast_recipients table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broadcast_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('broadcast_id');
            $table->foreignId('contact_id');
            $table->foreignId('message_id')->nullable();
            $table->json('variables')->nullable();
            $table->string('status')->default('pending');
            $table->text('error')->nullable();
            $table->json('provider_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('attempt_version')->default(0);
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->index(['broadcast_id', 'created_at'], 'broadcast_recipients_broadcast_created_at_index');
            $table->unique(['broadcast_id', 'contact_id'], 'broadcast_recipients_broadcast_id_contact_id_unique');
            $table->index(['broadcast_id', 'status'], 'broadcast_recipients_broadcast_id_status_index');
            $table->index(['broadcast_id', 'status', 'created_at'], 'broadcast_recipients_broadcast_status_created_at_index');
            $table->index('owner_id', 'broadcast_recipients_owner_id_index');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('message_id')->references('id')->on('messages')->nullOnDelete();
            $table->foreign('contact_id')->references('id')->on('contacts')->cascadeOnDelete();
            $table->foreign('broadcast_id')->references('id')->on('broadcasts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_recipients');
    }
};
