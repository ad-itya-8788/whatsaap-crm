<?php

// Ye file conversations table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('contact_id');
            $table->string('status')->default('open');
            $table->foreignId('assigned_agent_id')->nullable();
            $table->text('last_message_text')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('last_reply_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('first_inbound_at')->nullable();
            $table->boolean('ai_autoreply_disabled')->default(false);
            $table->unsignedInteger('ai_reply_count')->default(0);
            $table->text('ai_handoff_summary')->nullable();
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->index(['assigned_agent_id', 'last_message_at', 'updated_at', 'id'], 'conversations_agent_inbox_order_index');
            $table->index(['assigned_agent_id', 'unread_count'], 'conversations_agent_unread_index');
            $table->index(['assigned_agent_id', 'updated_at'], 'conversations_agent_updated_at_index');
            $table->index('closed_at', 'conversations_closed_at_index');
            $table->index('contact_id', 'conversations_contact_lookup_index');
            $table->index('created_at', 'conversations_created_at_index');
            $table->index('first_inbound_at', 'conversations_first_inbound_at_index');
            $table->index(['last_message_at', 'updated_at', 'id'], 'conversations_inbox_order_index');
            $table->unique(['owner_id', 'contact_id'], 'conversations_owner_contact_unique');
            $table->index(['status', 'assigned_agent_id', 'last_message_at'], 'conversations_status_agent_last_message_index');
            $table->index(['status', 'last_message_at', 'updated_at', 'id'], 'conversations_status_inbox_order_index');
            $table->index('unread_count', 'conversations_unread_count_index');
            $table->index('updated_at', 'conversations_updated_at_index');
            $table->index(['status', 'last_inbound_at', 'last_reply_at'], 'conversations_waiting_count_index');
            $table->index(['owner_id', 'assigned_agent_id', 'last_message_at', 'updated_at', 'id'], 'conversations_workspace_agent_order_index');
            $table->index(['owner_id', 'last_message_at', 'updated_at', 'id'], 'conversations_workspace_inbox_order_index');
            $table->index(['owner_id', 'assigned_agent_id', 'updated_at', 'id'], 'crm_conversations_owner_agent_updated');
            $table->index(['owner_id', 'closed_at'], 'crm_conversations_owner_closed');
            $table->index(['owner_id', 'created_at'], 'crm_conversations_owner_created');
            $table->index(['owner_id', 'updated_at', 'id'], 'crm_conversations_owner_updated');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('assigned_agent_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('contact_id')->references('id')->on('contacts')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
