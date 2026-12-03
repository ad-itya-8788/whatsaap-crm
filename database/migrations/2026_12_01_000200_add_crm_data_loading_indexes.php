<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'conversations' => [
            'conversations_agent_inbox_order_index' => ['assigned_agent_id', 'last_message_at', 'updated_at', 'id'],
            'conversations_status_inbox_order_index' => ['status', 'last_message_at', 'updated_at', 'id'],
            'conversations_agent_updated_at_index' => ['assigned_agent_id', 'updated_at'],
        ],
        'messages' => [
            'messages_conversation_updated_at_index' => ['conversation_id', 'updated_at'],
        ],
        'contacts' => [
            'contacts_name_index' => ['name'],
        ],
        'broadcasts' => [
            'broadcasts_created_at_index' => ['created_at'],
        ],
        'broadcast_recipients' => [
            'broadcast_recipients_broadcast_created_at_index' => ['broadcast_id', 'created_at'],
            'broadcast_recipients_broadcast_status_created_at_index' => ['broadcast_id', 'status', 'created_at'],
        ],
        'enquiry_api_logs' => [
            'enquiry_api_logs_api_key_id_id_index' => ['api_key_id', 'id'],
        ],
        'message_templates' => [
            'message_templates_status_name_index' => ['status', 'name'],
        ],
        'notifications' => [
            'notifications_user_id_id_index' => ['user_id', 'id'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $tableName => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (! Schema::hasIndex($tableName, $name)) {
                    Schema::table($tableName, fn (Blueprint $table) => $table->index($columns, $name));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::INDEXES, true) as $tableName => $indexes) {
            foreach (array_reverse(array_keys($indexes)) as $name) {
                if (Schema::hasIndex($tableName, $name)) {
                    Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex($name));
                }
            }
        }
    }
};
