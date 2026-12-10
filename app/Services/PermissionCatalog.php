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
        'edit' => 'Update',
        'send' => 'Send',
        'delete' => 'Delete',
        'export' => 'Export',
        'manage' => 'Manage',
        'assign' => 'Assign',
        'publish' => 'Publish',
        'activate' => 'Activate or deactivate',
        'sessions' => 'View sessions',
        'logs' => 'View execution logs',
    ];

    // Actions supported by actual existing CRM modules/routes.
    public const MODULE_ACTIONS = [
        'dashboard' => ['view'],
        'inbox' => ['view', 'create', 'edit', 'delete', 'send', 'assign', 'manage'],
        'notifications' => ['view', 'edit', 'delete'],
        'contacts' => ['view', 'create', 'edit', 'delete', 'export', 'manage'],
        'automations' => ['view', 'create', 'edit', 'delete', 'publish', 'activate', 'sessions', 'logs', 'manage'],
        'message_queue' => ['view', 'manage'],
        'broadcasts' => ['view', 'create', 'edit', 'delete', 'send', 'export', 'manage'],
        'ai_agents' => ['view', 'create', 'edit', 'delete', 'manage'],
        'workspace' => ['view', 'create', 'edit', 'delete', 'manage'],
        'templates' => ['view', 'create', 'edit', 'delete', 'send', 'manage'],
        'reports' => ['view', 'export'],
        'team' => ['view', 'create', 'edit', 'delete', 'manage', 'assign'],
        'settings' => ['view', 'create', 'edit', 'delete', 'export', 'manage'],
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

        return Cache::remember('permission_definitions.active.v2', 300, function () {
            return PermissionDefinition::query()
                ->where('is_active', true)
                ->get(['id', 'module_key', 'action_key', 'label'])
                ->sortBy(fn ($definition) => [
                    array_search($definition->module_key, array_keys(self::MODULE_ACTIONS), true),
                    array_search($definition->action_key, self::MODULE_ACTIONS[$definition->module_key] ?? [], true),
                ])->values();
        });
    }

    public static function syncDefinitions(): void
    {
        if (! Schema::hasTable('permission_definitions')) {
            return;
        }

        $now = now();
        $rows = [];
        foreach (self::MODULE_ACTIONS as $module => $actions) {
            $moduleLabel = Role::MODULES[$module]['label'] ?? ucfirst(str_replace('_', ' ', $module));
            foreach ($actions as $action) {
                $rows[] = [
                    'module_key' => $module,
                    'action_key' => $action,
                    'label' => $moduleLabel.' - '.(self::ACTIONS[$action] ?? ucfirst($action)),
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('permission_definitions')->upsert(
            $rows,
            ['module_key', 'action_key'],
            ['label', 'is_active', 'updated_at']
        );

        Cache::forget('permission_definitions.active.v2');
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

    public static function hasRoleConfiguration(int $organizationId, int $roleId): bool
    {
        return Schema::hasTable('organization_role_permission_configs')
            && DB::table('organization_role_permission_configs')->where([
                'organization_id' => $organizationId,
                'role_id' => $roleId,
            ])->exists();
    }

    public static function actionsForRole(Role $role, ?int $organizationId): array
    {
        return self::actionsForRoles(collect([$role]), $organizationId)[$role->id];
    }

    public static function actionsForRoles(Collection $roles, ?int $organizationId, ?Collection $definitions = null): array
    {
        $assignments = collect();
        $configured = collect();
        if ($organizationId && self::ready()) {
            $definitions ??= self::definitionsForOrganization($organizationId);
            $ids = $roles->pluck('id');
            $assignments = OrganizationRolePermission::query()->where('organization_id', $organizationId)
                ->whereIn('role_id', $ids)->get(['role_id', 'permission_definition_id'])->groupBy('role_id');
            if (Schema::hasTable('organization_role_permission_configs')) {
                $configured = DB::table('organization_role_permission_configs')->where('organization_id', $organizationId)
                    ->whereIn('role_id', $ids)->pluck('role_id')->flip();
            }
        }

        return $roles->mapWithKeys(function (Role $role) use ($assignments, $configured, $definitions) {
            $defaults = collect(self::MODULE_ACTIONS)->only($role->module_access ?? [])
                ->map(fn (array $actions) => $role->slug === 'viewer' ? ['view'] : $actions)->all();
            if ($role->is_active === false) {
                return [$role->id => []];
            }
            if ($definitions === null) {
                return [$role->id => $defaults];
            }

            $assigned = $assignments->get($role->id, collect())->pluck('permission_definition_id')->flip();
            $explicit = $assigned->isNotEmpty() || $configured->has($role->id);
            $actions = $definitions->filter(fn ($permission) => $explicit ? $assigned->has($permission->id)
                    : in_array($permission->action_key, $defaults[$permission->module_key] ?? [], true))
                ->groupBy('module_key')
                ->map(fn ($permissions) => $permissions->pluck('action_key')->all())
                ->filter(fn ($actions) => in_array('view', $actions, true))
                ->all();

            return [$role->id => $actions];
        })->all();
    }

    public static function definitionsForOrganization(?int $organizationId): Collection
    {
        $definitions = self::definitions();
        $entitled = $organizationId ? self::organizationEntitledPermissionIds($organizationId)->flip() : collect();

        return ($entitled->isEmpty() ? $definitions
            : $definitions->filter(fn ($permission) => $entitled->has($permission->id)))->values();
    }
}
