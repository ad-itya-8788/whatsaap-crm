<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'conversations' => [
            'conversations_agent_unread_index' => ['assigned_agent_id', 'unread_count'],
            'conversations_waiting_count_index' => ['status', 'last_inbound_at', 'last_reply_at'],
        ],
        'messages' => [
            'messages_status_created_at_index' => ['status', 'created_at'],
            'messages_sender_type_sender_id_index' => ['sender_type', 'sender_id'],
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
