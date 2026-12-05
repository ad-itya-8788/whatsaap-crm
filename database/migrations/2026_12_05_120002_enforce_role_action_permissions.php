<?php

use App\Services\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_role_permission_configs', function (Blueprint $table): void {
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['organization_id', 'role_id'], 'org_role_permission_config_primary');
        });

        DB::table('organization_role_permission_configs')->insertUsing(
            ['organization_id', 'role_id'],
            DB::table('organization_role_permissions')->whereNotNull('assigned_by_user_id')
                ->select(['organization_id', 'role_id'])->distinct(),
        );

        $old = DB::table('permission_definitions')->pluck('id', 'id');
        PermissionCatalog::syncDefinitions();
        $new = DB::table('permission_definitions')->whereNotIn('id', $old)->get();

        foreach ($new as $permission) {
            $sourceAction = match ($permission->action_key) {
                'send' => $permission->module_key === 'inbox' ? 'edit' : 'manage',
                'export' => 'manage',
                default => 'edit',
            };
            $source = DB::table('permission_definitions')->where('module_key', $permission->module_key)
                ->where('action_key', $sourceAction)->value('id');
            DB::table('organization_module_entitlements')->where('permission_definition_id', $source)
                ->orderBy('id')->chunkById(200, function ($rows) use ($permission): void {
                    DB::table('organization_module_entitlements')->insertOrIgnore($rows->map(fn ($row) => [
                        'organization_id' => $row->organization_id,
                        'permission_definition_id' => $permission->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ])->all());
                });
        }

        $viewerIds = DB::table('roles')->whereNull('owner_id')->where('slug', 'viewer')->pluck('id');
        DB::table('organization_role_permissions')->whereIn('role_id', $viewerIds)->whereNull('assigned_by_user_id')
            ->whereIn('permission_definition_id', DB::table('permission_definitions')->where('action_key', '!=', 'view')->select('id'))
            ->delete();

        $agentIds = DB::table('roles')->whereNull('owner_id')->where('slug', 'agent')->pluck('id');
        foreach ($new as $permission) {
            $sourceAction = match ($permission->action_key) {
                'send' => $permission->module_key === 'inbox' ? 'edit' : 'manage',
                'export' => 'manage',
                default => 'edit',
            };
            $source = DB::table('permission_definitions')->where('module_key', $permission->module_key)
                ->where('action_key', $sourceAction)->value('id');
            DB::table('organization_role_permissions')->whereIn('role_id', $agentIds)->whereNull('assigned_by_user_id')
                ->where('permission_definition_id', $source)->orderBy('id')->chunkById(200, function ($rows) use ($permission): void {
                    DB::table('organization_role_permissions')->insertOrIgnore($rows->map(fn ($row) => [
                        'organization_id' => $row->organization_id,
                        'role_id' => $row->role_id,
                        'permission_definition_id' => $permission->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ])->all());
                });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_role_permission_configs');
    }
};
