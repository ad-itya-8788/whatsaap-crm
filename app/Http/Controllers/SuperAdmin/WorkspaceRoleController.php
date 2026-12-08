<?php

// Ye selected organization ke roles aur permissions manage karta hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Role;
use App\Services\PermissionCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WorkspaceRoleController extends Controller
{
    // Selected workspace ka role aur permissions save karta hai.
    public function save(Request $request, Organization $organization, ?int $record = null)
    {
        $definitions = PermissionCatalog::definitionsForOrganization($organization->id)->keyBy('id');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'permission_ids' => ['present', 'array'],
            'permission_ids.*' => ['integer', 'distinct', Rule::in($definitions->keys()->all())],
        ]);
        $ids = array_map('intval', $data['permission_ids']);
        $groups = $definitions->only($ids)->groupBy('module_key');
        foreach ($groups as $group) {
            if (! $group->contains('action_key', 'view')) {
                throw ValidationException::withMessages(['permission_ids' => 'Select View for each module with additional actions.']);
            }
        }

        DB::transaction(function () use ($request, $organization, $record, $data, $ids): void {
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $currentIds = PermissionCatalog::definitionsForOrganization($organization->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (array_diff($ids, $currentIds)) {
                throw ValidationException::withMessages(['permission_ids' => 'Workspace module access changed. Refresh and try again.']);
            }
            $role = $record === null
                ? new Role(['owner_id' => $organization->owner_user_id, 'slug' => 'workspace_'.Str::lower(Str::random(20)), 'module_access' => [], 'is_active' => true])
                : $this->role($organization, $record, allowShared: true);
            if ($role->owner_id !== null) {
                $role->fill(['name' => $data['name']])->save();
            }
            $scope = ['organization_id' => $organization->id, 'role_id' => $role->id];
            DB::table('organization_role_permission_configs')->insertOrIgnore($scope);
            DB::table('organization_role_permissions')->where($scope)->delete();
            $now = now();
            foreach (array_chunk($ids, 250) as $chunk) {
                DB::table('organization_role_permissions')->insert(array_map(fn ($id) => $scope + [
                    'permission_definition_id' => $id, 'assigned_by_user_id' => $request->user()->id,
                    'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
            }
        });

        return back()->with('success', 'Workspace role saved.');
    }

    // Selected workspace role delete karta hai.
    public function destroy(Organization $organization, int $record)
    {
        DB::transaction(function () use ($organization, $record): void {
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $role = $this->role($organization, $record);
            if ($role->users()->exists()) {
                throw ValidationException::withMessages(['role' => 'Reassign users before deleting this role.']);
            }
            $scope = ['organization_id' => $organization->id, 'role_id' => $role->id];
            DB::table('organization_role_permissions')->where($scope)->delete();
            DB::table('organization_role_permission_configs')->where($scope)->delete();
            $role->delete();
        });

        return back()->with('success', 'Workspace role deleted.');
    }

    // Role ko selected organization ke scope mein fetch karta hai.
    private function role(Organization $organization, int $record, bool $allowShared = false): Role
    {
        return Role::query()->where(fn ($query) => $query
            ->where(fn ($tenant) => $tenant->where('owner_id', $organization->owner_user_id)->where('is_system', false))
            ->when($allowShared, fn ($roles) => $roles->orWhere(fn ($shared) => $shared->whereNull('owner_id')->whereIn('slug', ['agent', 'viewer']))))
            ->whereNotIn('slug', ['owner', 'super_admin'])->lockForUpdate()->findOrFail($record);
    }
}
