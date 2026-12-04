<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'messages' => [
            'messages_message_id_unique' => ['message_id'],
            'messages_idempotency_key_unique' => ['idempotency_key'],
        ],
        'pending_message_statuses' => [
            'pending_message_statuses_wamid_status_unique' => ['wamid', 'status'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                $scopedName = $name.'_owner';
                if (! Schema::hasIndex($table, $scopedName)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique(['owner_id', ...$columns], $scopedName));
                }
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($name));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($columns, $name));
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($name.'_owner'));
            }
        }
    }
};
