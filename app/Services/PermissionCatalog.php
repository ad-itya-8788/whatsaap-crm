<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationModuleEntitlement;
use App\Models\OrganizationRolePermission;
use App\Models\PermissionDefinition;
use App\Models\Role;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PermissionCatalog
{
    public const ACTIONS = [
        'view' => 'View',
        'create' => 'Create',
        'edit' => 'Edit',
        'delete' => 'Delete',
        'export' => 'Export',
        'manage' => 'Manage',
        'assign' => 'Assign',
    ];

    // Actions supported by actual existing CRM modules/routes.
    public const MODULE_ACTIONS = [
        'dashboard' => ['view'],
        'inbox' => ['view', 'create', 'edit', 'delete', 'assign', 'manage'],
        'notifications' => ['view', 'edit', 'delete'],
        'contacts' => ['view', 'create', 'edit', 'delete', 'export', 'manage'],
        'broadcasts' => ['view', 'create', 'edit', 'delete', 'manage'],
        'ai_agents' => ['view', 'create', 'edit', 'manage'],
        'workspace' => ['view', 'create', 'edit', 'delete', 'manage'],
        'templates' => ['view', 'create', 'edit', 'delete', 'manage'],
        'reports' => ['view', 'export'],
        'team' => ['view', 'create', 'edit', 'delete', 'manage', 'assign'],
        'settings' => ['view', 'create', 'edit', 'delete', 'manage'],
    ];

    public static function ready(): bool
    {
        return Schema::hasTable('permission_definitions')
            && Schema::hasTable('organization_module_entitlements')
            && Schema::hasTable('organization_role_permissions')
            && Schema::hasTable('roles');
    }

    public static function definitions(): Collection
    {
        if (! Schema::hasTable('permission_definitions')) {
            return collect();
        }

        return Cache::remember('permission_definitions.active.v1', 300, function () {
            return PermissionDefinition::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('module_key')
                ->orderBy('action_key')
                ->get();
        });
    }

    public static function syncDefinitions(): void
    {
        if (! Schema::hasTable('permission_definitions')) {
            return;
        }

        $now = now();
        $rows = [];
        $sort = 0;
        foreach (self::MODULE_ACTIONS as $module => $actions) {
            $moduleLabel = Role::MODULES[$module]['label'] ?? ucfirst(str_replace('_', ' ', $module));
            foreach ($actions as $action) {
                $rows[] = [
                    'module_key' => $module,
                    'action_key' => $action,
                    'label' => $moduleLabel.' - '.(self::ACTIONS[$action] ?? ucfirst($action)),
                    'description' => null,
                    'sort_order' => $sort++,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('permission_definitions')->upsert(
            $rows,
            ['module_key', 'action_key'],
            ['label', 'sort_order', 'is_active', 'updated_at']
        );

        Cache::forget('permission_definitions.active.v1');
    }

    public static function organizationEntitledPermissionIds(int $organizationId): Collection
    {
        if (! self::ready()) {
            return collect();
        }

        return OrganizationModuleEntitlement::query()
            ->where('organization_id', $organizationId)
            ->pluck('permission_definition_id');
    }

    public static function rolePermissionIds(int $organizationId, int $roleId): Collection
    {
        if (! self::ready()) {
            return collect();
        }

        return OrganizationRolePermission::query()
            ->where('organization_id', $organizationId)
            ->where('role_id', $roleId)
            ->pluck('permission_definition_id');
    }

    public static function effectiveModulesForRole(Role $role, ?int $organizationId): array
    {
        $legacy = array_values(array_filter((array) ($role->module_access ?? []), fn ($m) => is_string($m) && isset(Role::MODULES[$m])));

        if (! $organizationId || ! self::ready()) {
            return $legacy;
        }

        $entitled = self::organizationEntitledPermissionIds($organizationId);
        if ($entitled->isEmpty()) {
            // Backward compatibility before first entitlement backfill.
            return $legacy;
        }

        $assigned = self::rolePermissionIds($organizationId, (int) $role->id);
        if ($assigned->isEmpty()) {
            // Backward compatibility for orgs/roles not configured yet.
            return $legacy;
        }

        $allowedIds = $entitled->intersect($assigned)->values();
        if ($allowedIds->isEmpty()) {
            return [];
        }

        return PermissionDefinition::query()
            ->whereIn('id', $allowedIds)
            ->where('is_active', true)
            ->where('action_key', 'view')
            ->pluck('module_key')
            ->unique()
            ->values()
            ->all();
    }

    public static function roleHasPermission(Role $role, ?int $organizationId, string $module, string $action = 'view'): bool
    {
        if ($action === 'view' && ! self::ready()) {
            return in_array($module, (array) ($role->module_access ?? []), true);
        }

        if (! $organizationId || ! self::ready()) {
            return $action === 'view'
                ? in_array($module, (array) ($role->module_access ?? []), true)
                : in_array($module, (array) ($role->module_access ?? []), true); // legacy module-only fallback
        }

        $permission = PermissionDefinition::query()
            ->where('module_key', $module)
            ->where('action_key', $action)
            ->where('is_active', true)
            ->first();

        if (! $permission) {
            return $action === 'view' && in_array($module, (array) ($role->module_access ?? []), true);
        }

        $entitled = OrganizationModuleEntitlement::query()
            ->where('organization_id', $organizationId)
            ->where('permission_definition_id', $permission->id)
            ->exists();

        if (! $entitled) {
            return false; // Super Admin did not grant it.
        }

        $assigned = OrganizationRolePermission::query()
            ->where('organization_id', $organizationId)
            ->where('role_id', $role->id)
            ->where('permission_definition_id', $permission->id)
            ->exists();

        if ($assigned) {
            return true;
        }

        // Backward compatibility: legacy module_access implies view/manage until owner configures.
        $hasAnyAssignment = OrganizationRolePermission::query()
            ->where('organization_id', $organizationId)
            ->where('role_id', $role->id)
            ->exists();

        if (! $hasAnyAssignment) {
            return in_array($module, (array) ($role->module_access ?? []), true);
        }

        return false;
    }

    public static function syncLegacyModuleAccess(Role $role, ?int $organizationId = null): void
    {
        $modules = self::effectiveModulesForRole($role, $organizationId);
        $role->forceFill(['module_access' => array_values($modules)])->save();
    }
}
