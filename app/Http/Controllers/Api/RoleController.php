<?php

// Ye Team page ke workspace roles aur module access manage karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationRolePermission;
use App\Models\PermissionDefinition;
use App\Models\Role;
use App\Services\PermissionCatalog;
use App\Support\AccountContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    // Workspace roles ki list fetch karta hai.
    public function index()
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId, 403);
        $user = request()->user();
        abort_unless($user && $user->isOwner(), 403);

        abort_unless(PermissionCatalog::ready(), 503, 'Role permissions require the database migrations.');
        $organization = Organization::query()->where('owner_user_id', $ownerId)->first(['id', 'name']);
        $definitions = PermissionCatalog::definitionsForOrganization($organization?->id);

        $roles = Role::query()
            ->select(['id', 'name', 'slug', 'description', 'module_access', 'is_system', 'is_active', 'owner_id'])
            ->visibleTo($ownerId) // global + legacy owner-custom roles
            ->where('slug', '!=', 'super_admin')
            ->withCount(['users' => fn ($query) => $query->where(fn ($tenant) => $tenant->where('owner_id', $ownerId)->orWhere('id', $ownerId))])
            ->orderByRaw("CASE WHEN slug='owner' THEN 0 WHEN owner_id IS NULL THEN 1 ELSE 2 END")
            ->orderBy('name')
            ->get();

        $effective = PermissionCatalog::actionsForRoles($roles, $organization?->id, $definitions);
        $roles->each(function ($role) use ($definitions, $effective) {
            $actions = $role->slug === 'owner'
                ? PermissionCatalog::MODULE_ACTIONS
                : ($effective[$role->id] ?? []);
            $ids = $definitions->filter(fn ($definition) =>
                in_array($definition->action_key, $actions[$definition->module_key] ?? [], true))
                ->pluck('id')->map(fn ($id) => (int) $id)->values();
            $role->setAttribute('permission_ids', $ids);
            $role->setAttribute('module_access', array_keys($actions));
        });

        return response()->json([
            'roles' => $roles,
            'can_manage' => $user->hasPermission('team', 'manage'),
            'can_create' => $user->hasPermission('team', 'create') && $user->hasPermission('team', 'manage'),
            'modules' => Role::MODULES,
            'definitions' => $definitions->map->only(['id', 'module_key', 'action_key', 'label']),
            'entitled_permission_ids' => $definitions->pluck('id')->map(fn ($id) => (int) $id)->values(),
            'organization' => $organization,
        ]);
    }

    // Workspace mein naya role banata hai.
    public function store(Request $request)
    {
        $owner = $request->user();
        abort_unless($owner?->isOwner(), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
        ]);

        return DB::transaction(function () use ($request, $owner, $data) {
            Organization::query()->firstOrCreate(
                ['owner_user_id' => $owner->id],
                ['name' => $owner->name, 'status' => Organization::STATUS_ACTIVE],
            );
            $role = Role::create([
                'owner_id' => $owner->id,
                'name' => $data['name'],
                'slug' => 'workspace_'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(16)),
                'module_access' => [],
                'is_active' => true,
                'is_system' => false,
            ]);
            $this->update($request, $role);

            return response()->json(['id' => $role->id], 201);
        });
    }

    // Role aur uska module access update karta hai.
    public function update(Request $request, Role $role)
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId, 403);
        $user = $request->user();
        abort_unless($user && $user->isOwner(), 403);
        abort_if(in_array($role->slug, ['owner', 'super_admin'], true), 403);
        abort_unless($role->owner_id === null || (int) $role->owner_id === (int) $ownerId, 403);

        abort_unless(PermissionCatalog::ready() && \Illuminate\Support\Facades\Schema::hasTable('organization_role_permission_configs'),
            503, 'Role permissions require the database migrations.');
        $organization = Organization::query()->firstOrCreate(
            ['owner_user_id' => $ownerId],
            ['name' => $user->name, 'status' => Organization::STATUS_ACTIVE],
        );

        $entitledIds = PermissionCatalog::definitionsForOrganization($organization->id)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'permission_ids' => ['present', 'array'],
            'permission_ids.*' => ['integer', 'distinct', Rule::in($entitledIds)],
        ]);

        $ids = collect($data['permission_ids'])->map(fn ($id) => (int) $id)->unique()->values();

        $selected = PermissionDefinition::query()->whereIn('id', $ids)->get()->groupBy('module_key');
        foreach ($selected as $permissions) {
            if (! $permissions->contains('action_key', 'view')) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'permission_ids' => 'Select View for every module with additional permissions.',
                ]);
            }
        }

        DB::transaction(function () use ($organization, $role, $ids, $request, $data) {
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            if ($role->owner_id !== null && isset($data['name'])) {
                $role->update(['name' => $data['name']]);
            }
            DB::table('organization_role_permission_configs')->insertOrIgnore([
                'organization_id' => $organization->id,
                'role_id' => $role->id,
            ]);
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

        });

        return response()->json(['ok' => true]);
    }

    // Selected workspace role delete karta hai.
    public function destroy(Role $role)
    {
        abort(403, 'Global roles are managed by Super Admin.');
    }
}
