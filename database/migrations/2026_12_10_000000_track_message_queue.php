<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', fn (Blueprint $table) => $table->softDeletes());
        Schema::table('broadcast_recipients', function (Blueprint $table): void {
            $table->unsignedBigInteger('queue_connection_id')->nullable();
            $table->index(['owner_id', 'status', 'id'], 'broadcast_queue_owner_status');
        });
        Schema::table('messages', function (Blueprint $table): void {
            $table->unsignedBigInteger('queue_connection_id')->nullable();
            $table->unsignedInteger('queue_attempts')->default(0);
            $table->timestamp('queue_processed_at')->nullable();
            $table->longText('queue_retry_data')->nullable();
            $table->index(['owner_id', 'status', 'id'], 'message_queue_owner_status');
        });
        Schema::table('enquiry_api_logs', fn (Blueprint $table) => $table->index(
            ['owner_id', 'source', 'enquiry_id'], 'enquiry_workspace_reference'
        ));
        \App\Services\PermissionCatalog::syncDefinitions();
        foreach (['view' => 'view', 'send' => 'manage'] as $existing => $new) {
            $permission = DB::table('permission_definitions')->where('module_key', 'message_queue')
                ->where('action_key', $new)->value('id');
            $organizations = DB::table('organization_module_entitlements as e')
                ->join('permission_definitions as p', 'p.id', '=', 'e.permission_definition_id')
                ->where('p.module_key', 'broadcasts')->where('p.action_key', $existing);
            DB::table('organization_module_entitlements')->insertOrIgnoreUsing(
                ['organization_id', 'permission_definition_id', 'created_at', 'updated_at'],
                $organizations->select('e.organization_id')->selectRaw('?, ?, ?', [$permission, now(), now()])
            );
        }
    }

    public function down(): void
    {
        Schema::table('enquiry_api_logs', fn (Blueprint $table) => $table->dropIndex('enquiry_workspace_reference'));
        Schema::table('messages', function (Blueprint $table): void {
            $table->dropIndex('message_queue_owner_status');
            $table->dropColumn(['queue_connection_id', 'queue_attempts', 'queue_processed_at', 'queue_retry_data']);
        });
        Schema::table('broadcast_recipients', function (Blueprint $table): void {
            $table->dropIndex('broadcast_queue_owner_status');
            $table->dropColumn('queue_connection_id');
        });
        Schema::table('broadcasts', fn (Blueprint $table) => $table->dropSoftDeletes());
        DB::table('permission_definitions')->where('module_key', 'message_queue')->update(['is_active' => false]);
        \Illuminate\Support\Facades\Cache::forget('permission_definitions.active.v2');
    }
};
