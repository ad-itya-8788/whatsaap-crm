<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'users' => [
            'users_active_last_seen_index' => ['is_active', 'last_seen_at'],
        ],
        'custom_fields' => [
            'custom_fields_active_label_index' => ['is_active', 'label'],
        ],
        'message_templates' => [
            'message_templates_meta_template_id_index' => ['meta_template_id'],
        ],
        'conversations' => [
            'conversations_created_at_index' => ['created_at'],
            'conversations_closed_at_index' => ['closed_at'],
            'conversations_first_inbound_at_index' => ['first_inbound_at'],
        ],
        'messages' => [
            'messages_sender_type_created_at_index' => ['sender_type', 'created_at'],
        ],
        'broadcasts' => [
            'broadcasts_status_scheduled_at_index' => ['status', 'scheduled_at'],
        ],
        'notifications' => [
            'notifications_user_created_at_index' => ['user_id', 'created_at'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $tableName => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (! Schema::hasIndex($tableName, $name)) {
                    Schema::table($tableName, function (Blueprint $table) use ($columns, $name): void {
                        $table->index($columns, $name);
                    });
                }
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::INDEXES, true) as $tableName => $indexes) {
            foreach (array_reverse(array_keys($indexes)) as $name) {
                if (Schema::hasIndex($tableName, $name)) {
                    Schema::table($tableName, function (Blueprint $table) use ($name): void {
                        $table->dropIndex($name);
                    });
                }
            }
        }
    }
};
