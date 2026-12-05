<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broadcast_recipients', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('broadcast_id');
            $table->unsignedBigInteger('contact_id');
            $table->unsignedBigInteger('message_id')->nullable();
            $table->json('variables')->nullable();
            $table->string('status')->default('pending');
            $table->text('error')->nullable();
            $table->json('provider_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('attempt_version')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique(['broadcast_id', 'contact_id'], 'broadcast_recipients_broadcast_id_contact_id_unique');
            $table->index(['broadcast_id', 'created_at'], 'broadcast_recipients_broadcast_created_at_index');
            $table->index(['broadcast_id', 'status'], 'broadcast_recipients_broadcast_id_status_index');
            $table->index(['broadcast_id', 'status', 'created_at'], 'broadcast_recipients_broadcast_status_created_at_index');
            $table->index('owner_id', 'broadcast_recipients_owner_id_index');
            $table->index('message_id', 'broadcast_recipients_message_id_foreign');
            $table->index('contact_id', 'broadcast_recipients_contact_id_foreign');

            $table->foreign('broadcast_id', 'broadcast_recipients_broadcast_id_foreign')->references('id')->on('broadcasts')->onDelete('cascade');
            $table->foreign('contact_id', 'broadcast_recipients_contact_id_foreign')->references('id')->on('contacts')->onDelete('cascade');
            $table->foreign('message_id', 'broadcast_recipients_message_id_foreign')->references('id')->on('messages')->onDelete('set null');
            $table->foreign('owner_id', 'broadcast_recipients_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_recipients');
    }
};
