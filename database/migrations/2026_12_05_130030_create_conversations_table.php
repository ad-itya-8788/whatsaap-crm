<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('contact_id');
            $table->string('status')->default('open');
            $table->unsignedBigInteger('assigned_agent_id')->nullable();
            $table->text('last_message_text')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('last_reply_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('first_inbound_at')->nullable();
            $table->boolean('ai_autoreply_disabled')->default(0);
            $table->unsignedInteger('ai_reply_count')->default(0);
            $table->text('ai_handoff_summary')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique(['owner_id', 'contact_id'], 'conversations_owner_contact_unique');
            $table->index(['assigned_agent_id', 'last_message_at', 'updated_at', 'id'], 'conversations_agent_inbox_order_index');
            $table->index(['assigned_agent_id', 'unread_count'], 'conversations_agent_unread_index');
            $table->index(['assigned_agent_id', 'updated_at'], 'conversations_agent_updated_at_index');
            $table->index('closed_at', 'conversations_closed_at_index');
            $table->index('contact_id', 'conversations_contact_lookup_index');
            $table->index('created_at', 'conversations_created_at_index');
            $table->index('first_inbound_at', 'conversations_first_inbound_at_index');
            $table->index(['last_message_at', 'updated_at', 'id'], 'conversations_inbox_order_index');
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
            $table->index(['owner_id', 'status', 'last_message_at', 'updated_at', 'id'], 'crm_conversations_owner_status_list');
            $table->index(['owner_id', 'unread_count'], 'crm_conversations_owner_unread');

            $table->foreign('assigned_agent_id', 'conversations_assigned_agent_id_foreign')->references('id')->on('users')->onDelete('set null');
            $table->foreign('contact_id', 'conversations_contact_id_foreign')->references('id')->on('contacts')->onDelete('cascade');
            $table->foreign('owner_id', 'conversations_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
