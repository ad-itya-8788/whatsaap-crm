<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationModuleEntitlement;
use App\Models\OrganizationRolePermission;
use App\Models\PermissionDefinition;
use App\Models\Role;
use App\Services\PlatformPermissionBootstrap;
use App\Support\AccountContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    public function index()
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId, 403);
        $user = request()->user();
        abort_unless($user && $user->isOwner(), 403);

        PlatformPermissionBootstrap::sync();
        $organization = Organization::query()->firstOrCreate(
            ['owner_user_id' => $ownerId],
            ['name' => $user->name ?: 'Organization', 'status' => Organization::STATUS_ACTIVE]
        );

        $entitledIds = OrganizationModuleEntitlement::query()
            ->where('organization_id', $organization->id)
            ->pluck('permission_definition_id');

        // Backward-compatible fallback: if entitlements not configured yet, expose full catalog.
        if ($entitledIds->isEmpty()) {
            $entitledIds = PermissionDefinition::query()->where('is_active', true)->pluck('id');
        }

        $definitions = PermissionDefinition::query()
            ->whereIn('id', $entitledIds)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'module_key', 'action_key', 'label']);

        $roles = Role::query()
            ->visibleTo($ownerId) // global + legacy owner-custom roles
            ->where('slug', '!=', 'super_admin')
            ->where(function ($q) { $q->where('is_active', true)->orWhereNull('is_active'); })
            ->withCount(['users' => fn ($q) => $q->where('owner_id', $ownerId)->orWhere('id', $ownerId)])
            ->orderByRaw("CASE WHEN slug='owner' THEN 0 WHEN owner_id IS NULL THEN 1 ELSE 2 END")
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'description', 'module_access', 'is_system', 'is_active', 'owner_id']);

        $assignments = OrganizationRolePermission::query()
            ->where('organization_id', $organization->id)
            ->whereIn('permission_definition_id', $entitledIds)
            ->get(['role_id', 'permission_definition_id'])
            ->groupBy('role_id')
            ->map(fn ($rows) => $rows->pluck('permission_definition_id')->map(fn ($id) => (int) $id)->values());

        $roles->each(function ($role) use ($assignments, $definitions) {
            $assigned = $assignments->get($role->id);
            // Legacy fallback: if no assignment rows yet, derive from module_access within entitlements.
            if ($assigned === null) {
                $modules = array_values((array) ($role->module_access ?? []));
                $assigned = $definitions->whereIn('module_key', $modules)->pluck('id')->map(fn ($id) => (int) $id)->values();
            }
            $role->setAttribute('permission_ids', $assigned);
            $role->setAttribute('module_access', $definitions->whereIn('id', $assigned)->pluck('module_key')->unique()->values());
        });

        return response()->json([
            'roles' => $roles,
            'modules' => Role::MODULES,
            'definitions' => $definitions,
            'entitled_permission_ids' => $entitledIds->map(fn ($id) => (int) $id)->values(),
            'organization' => ['id' => $organization->id, 'name' => $organization->name],
        ]);
    }

    public function store(Request $request)
    {
        abort(403, 'Global roles are created by Super Admin.');
    }

    public function update(Request $request, Role $role)
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId, 403);
        $user = $request->user();
        abort_unless($user && $user->isOwner(), 403);
        abort_if($role->slug === 'super_admin', 403);
        abort_unless($role->owner_id === null || (int) $role->owner_id === (int) $ownerId, 403);

        PlatformPermissionBootstrap::sync();
        $organization = Organization::query()->where('owner_user_id', $ownerId)->firstOrFail();

        $entitledIds = OrganizationModuleEntitlement::query()
            ->where('organization_id', $organization->id)
            ->pluck('permission_definition_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($entitledIds === []) {
            $entitledIds = PermissionDefinition::query()->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $data = $request->validate([
            'permission_ids' => ['present', 'array'],
            'permission_ids.*' => ['integer', 'distinct', Rule::in($entitledIds)],
        ]);

        $ids = collect($data['permission_ids'])->map(fn ($id) => (int) $id)->unique()->values();

        DB::transaction(function () use ($organization, $role, $ids, $request) {
            OrganizationRolePermission::query()
                ->where('organization_id', $organization->id)
                ->where('role_id', $role->id)
                ->whereNotIn('permission_definition_id', $ids->all())
                ->delete();

            $now = now();
            $rows = $ids->map(fn ($id) => [
                'organization_id' => $organization->id,
                'role_id' => $role->id,
                'permission_definition_id' => $id,
                'assigned_by_user_id' => $request->user()->id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('organization_role_permissions')->upsert(
                    $chunk,
                    ['organization_id', 'role_id', 'permission_definition_id'],
                    ['assigned_by_user_id', 'updated_at']
                );
            }

            // Keep legacy module_access in sync for compatibility/UI.
            $modules = PermissionDefinition::query()->whereIn('id', $ids->all())->where('action_key', 'view')->pluck('module_key')->unique()->values()->all();
            $role->forceFill(['module_access' => $modules])->save();
        });

        return response()->json(['ok' => true]);
    }

    public function destroy(Role $role)
    {
        abort(403, 'Global roles are managed by Super Admin.');
    }
}
