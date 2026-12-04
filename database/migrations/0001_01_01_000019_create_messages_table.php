<?php

// Ye file messages table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id');
            $table->string('sender_type');
            $table->foreignId('sender_id')->nullable();
            $table->string('content_type')->default('text');
            $table->text('content_text')->nullable();
            $table->string('media_url')->nullable();
            $table->string('media_type')->nullable();
            $table->string('filename')->nullable();
            $table->string('template_name')->nullable();
            $table->string('message_id')->nullable();
            $table->string('status')->default('sent');
            $table->foreignId('reply_to_message_id')->nullable();
            $table->string('interactive_reply_id')->nullable();
            $table->json('interactive_payload')->nullable();
            $table->boolean('ai_generated')->default(false);
            $table->integer('error_code')->nullable();
            $table->string('error_title')->nullable();
            $table->text('error_details')->nullable();
            $table->timestamp('provider_timestamp')->nullable();
            $table->string('idempotency_key', 128)->nullable();
            $table->char('idempotency_hash', 64)->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->index(['owner_id', 'created_at'], 'crm_messages_owner_created');
            $table->index(['owner_id', 'status', 'created_at'], 'crm_messages_owner_status_created');
            $table->index(['conversation_id', 'created_at'], 'messages_conversation_id_created_at_index');
            $table->index(['conversation_id', 'id'], 'messages_conversation_id_id_index');
            $table->index(['conversation_id', 'updated_at'], 'messages_conversation_updated_at_index');
            $table->index('created_at', 'messages_created_at_index');
            $table->unique(['owner_id', 'idempotency_key'], 'messages_idempotency_key_unique_owner');
            $table->unique(['owner_id', 'message_id'], 'messages_message_id_unique_owner');
            $table->index(['sender_type', 'created_at'], 'messages_sender_type_created_at_index');
            $table->index(['sender_type', 'id'], 'messages_sender_type_id_index');
            $table->index(['sender_type', 'sender_id'], 'messages_sender_type_sender_id_index');
            $table->index(['status', 'created_at'], 'messages_status_created_at_index');
            $table->index(['owner_id', 'conversation_id', 'id'], 'messages_workspace_thread_index');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('reply_to_message_id')->references('id')->on('messages')->nullOnDelete();
            $table->foreign('sender_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('conversation_id')->references('id')->on('conversations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
