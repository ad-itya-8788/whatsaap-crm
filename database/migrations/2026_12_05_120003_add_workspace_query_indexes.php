<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'users' => [
            'crm_users_owner_role_id' => ['owner_id', 'role_id', 'id'],
        ],
        'roles' => [
            'crm_roles_owner_active_name' => ['owner_id', 'is_active', 'name'],
        ],
        'organizations' => [
            'crm_orgs_status_name_id' => ['status', 'name', 'id'],
        ],
        'conversations' => [
            'crm_conversations_owner_status_list' => ['owner_id', 'status', 'last_message_at', 'updated_at', 'id'],
            'crm_conversations_owner_unread' => ['owner_id', 'unread_count'],
        ],
        'messages' => [
            'crm_messages_owner_sender_cursor' => ['owner_id', 'sender_type', 'id'],
        ],
        'notifications' => [
            'crm_notifications_owner_user_created' => ['owner_id', 'user_id', 'created_at', 'id'],
        ],
        'broadcasts' => [
            'crm_broadcasts_owner_status_created' => ['owner_id', 'status', 'created_at', 'id'],
        ],
        'message_templates' => [
            'crm_templates_owner_status_name' => ['owner_id', 'status', 'name'],
        ],
        'quick_replies' => [
            'crm_quick_replies_owner_title' => ['owner_id', 'title'],
        ],
        'enquiry_api_logs' => [
            'crm_enquiry_logs_owner_created' => ['owner_id', 'created_at', 'id'],
            'crm_enquiry_logs_owner_status_created' => ['owner_id', 'status', 'created_at', 'id'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            $existing = Schema::getIndexes($table);
            foreach ($indexes as $name => $columns) {
                $covered = collect($existing)->contains(fn (array $index) =>
                    array_slice($index['columns'], 0, count($columns)) === $columns);
                if (! $covered) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::INDEXES, true) as $table => $indexes) {
            $names = array_intersect(array_keys($indexes), Schema::getIndexListing($table));
            if ($names !== []) {
                Schema::table($table, function (Blueprint $blueprint) use ($names): void {
                    foreach ($names as $name) {
                        $blueprint->dropIndex($name);
                    }
                });
            }
        }
    }
};
