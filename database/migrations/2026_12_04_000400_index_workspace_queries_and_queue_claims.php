<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'conversations' => [
            'crm_conversations_owner_updated' => ['owner_id', 'updated_at', 'id'],
            'crm_conversations_owner_agent_updated' => ['owner_id', 'assigned_agent_id', 'updated_at', 'id'],
            'crm_conversations_owner_created' => ['owner_id', 'created_at'],
            'crm_conversations_owner_closed' => ['owner_id', 'closed_at'],
        ],
        'messages' => [
            'crm_messages_owner_created' => ['owner_id', 'created_at'],
            'crm_messages_owner_status_created' => ['owner_id', 'status', 'created_at'],
        ],
        'contacts' => [
            'crm_contacts_owner_updated' => ['owner_id', 'updated_at', 'id'],
        ],
        'broadcasts' => [
            'crm_broadcasts_owner_created' => ['owner_id', 'created_at', 'id'],
        ],
        'message_templates' => [
            'crm_templates_owner_updated' => ['owner_id', 'updated_at', 'id'],
        ],
        'notifications' => [
            'crm_notifications_owner_user_cursor' => ['owner_id', 'user_id', 'id'],
        ],
        'jobs' => [
            'crm_jobs_claim' => ['queue', 'reserved_at', 'available_at', 'id'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (! Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
                }
            }
        }
    }
};
