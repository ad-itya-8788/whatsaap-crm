<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationModuleEntitlement;
use App\Models\OrganizationRolePermission;
use App\Models\PermissionDefinition;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PlatformPermissionBootstrap
{
    public static function sync(): void
    {
        if (! PermissionCatalog::ready()) {
            return;
        }

        PermissionCatalog::syncDefinitions();

        // Ensure global system roles exist.
        $globalRoles = [
            ['name' => 'Super Admin', 'slug' => 'super_admin', 'description' => 'Platform administrator with full Super Admin console access.', 'module_access' => array_keys(Role::MODULES), 'is_system' => true],
            ['name' => 'Owner', 'slug' => 'owner', 'description' => 'Organization owner with access to granted workspace modules.', 'module_access' => array_keys(Role::MODULES), 'is_system' => true],
            ['name' => 'Agent', 'slug' => 'agent', 'description' => 'Standard workspace agent role.', 'module_access' => ['dashboard', 'inbox', 'notifications', 'contacts', 'broadcasts', 'ai_agents', 'workspace', 'templates', 'reports', 'settings'], 'is_system' => true],
            ['name' => 'Viewer', 'slug' => 'viewer', 'description' => 'Read-focused workspace role.', 'module_access' => ['dashboard', 'inbox', 'notifications', 'contacts', 'workspace', 'templates', 'reports'], 'is_system' => true],
        ];

        foreach ($globalRoles as $role) {
            Role::query()->firstOrCreate(
                ['slug' => $role['slug'], 'owner_id' => null],
                $role + ['owner_id' => null, 'is_active' => true]
            );
        }

        self::backfillOrganizationEntitlements();
        self::backfillOrganizationRolePermissions();
    }

    public static function backfillOrganizationEntitlements(): void
    {
        if (! Schema::hasTable('organizations') || ! Schema::hasTable('permission_definitions')) {
            return;
        }

        $permissionIds = PermissionDefinition::query()->where('is_active', true)->pluck('id');
        if ($permissionIds->isEmpty()) {
            return;
        }

        Organization::query()->select('id')->orderBy('id')->chunkById(100, function ($orgs) use ($permissionIds) {
            $now = now();
            foreach ($orgs as $org) {
                $existing = OrganizationModuleEntitlement::query()->where('organization_id', $org->id)->exists();
                if ($existing) {
                    continue; // do not overwrite Super Admin decisions
                }
                $rows = [];
                foreach ($permissionIds as $pid) {
                    $rows[] = [
                        'organization_id' => $org->id,
                        'permission_definition_id' => $pid,
                        'granted_by_user_id' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('organization_module_entitlements')->insertOrIgnore($chunk);
                }
            }
        });
    }

    public static function backfillOrganizationRolePermissions(): void
    {
        if (! self::tablesReady()) {
            return;
        }

        $definitions = PermissionDefinition::query()->where('is_active', true)->get();
        $byModule = $definitions->groupBy('module_key');

        Organization::query()->select('id', 'owner_user_id')->orderBy('id')->chunkById(50, function ($orgs) use ($byModule) {
            foreach ($orgs as $org) {
                $entitledIds = OrganizationModuleEntitlement::query()
                    ->where('organization_id', $org->id)
                    ->pluck('permission_definition_id')
                    ->flip();

                if ($entitledIds->isEmpty()) {
                    continue;
                }

                $roles = Role::query()
                    ->where(function ($q) use ($org) {
                        $q->whereNull('owner_id')->orWhere('owner_id', $org->owner_user_id);
                    })
                    ->where('slug', '!=', 'super_admin')
                    ->get();

                foreach ($roles as $role) {
                    $hasAny = OrganizationRolePermission::query()
                        ->where('organization_id', $org->id)
                        ->where('role_id', $role->id)
                        ->exists();
                    if ($hasAny || PermissionCatalog::hasRoleConfiguration($org->id, $role->id)) {
                        continue; // preserve owner-configured assignments
                    }

                    $modules = array_values(array_filter((array) ($role->module_access ?? [])));
                    $rows = [];
                    $now = now();
                    foreach ($modules as $module) {
                        foreach (($byModule[$module] ?? collect()) as $permission) {
                            if (! isset($entitledIds[$permission->id]) || ($role->slug === 'viewer' && $permission->action_key !== 'view')) {
                                continue; // never grant beyond entitlement
                            }
                            $rows[] = [
                                'organization_id' => $org->id,
                                'role_id' => $role->id,
                                'permission_definition_id' => $permission->id,
                                'assigned_by_user_id' => null,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }

                    foreach (array_chunk($rows, 500) as $chunk) {
                        DB::table('organization_role_permissions')->insertOrIgnore($chunk);
                    }
                }
            }
        });
    }

    private static function tablesReady(): bool
    {
        return Schema::hasTable('organizations')
            && Schema::hasTable('roles')
            && Schema::hasTable('permission_definitions')
            && Schema::hasTable('organization_module_entitlements')
            && Schema::hasTable('organization_role_permissions');
    }
}
