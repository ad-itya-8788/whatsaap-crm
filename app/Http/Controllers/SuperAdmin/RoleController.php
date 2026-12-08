<?php

// Ye Super Admin ke role settings aur permissions manage karta hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\PlatformPermissionBootstrap;
use App\Support\BackendExceptionLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RoleController extends Controller
{
    // Platform roles ki list fetch karta hai.
    public function index(): Response
    {
        $modules = [];
        foreach (Role::MODULES as $key => $module) {
            $modules[] = ['key' => $key, 'label' => $module['label'], 'path' => $module['path']];
        }

        return Inertia::render('SuperAdmin/Roles/Index', [
            'roles' => Inertia::defer(function () {
                PlatformPermissionBootstrap::sync();

                return Role::query()->whereNull('owner_id')->withCount('users')->orderBy('name')->orderBy('id')->paginate(25);
            }),
            'modules' => $modules,
        ]);
    }

    // Naya platform role save karta hai.
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'slug' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_\\-]+$/', Rule::unique('roles', 'slug')->whereNull('owner_id')],
            'description' => ['nullable', 'string', 'max:255'],
            'module_access' => ['present', 'array', 'list', 'max:20'],
            'module_access.*' => ['required', 'distinct', Rule::in(array_keys(Role::MODULES))],
        ]);

        $slug = ($data['slug'] ?? null) ?: \Illuminate\Support\Str::slug($data['name'], '_');
        if ($slug === '' || Role::query()->whereNull('owner_id')->where('slug', $slug)->exists()) {
            return back()->withErrors(['slug' => 'This role slug already exists.']);
        }

        $role = Role::create([
            'owner_id' => null,
            'name' => $data['name'],
            'slug' => $slug,
            'description' => $data['description'] ?? null,
            'module_access' => array_values($data['module_access']),
            'is_active' => true,
            'is_system' => false,
        ]);


        return back()->with('success', 'Global role created.');
    }

    // Selected platform role update karta hai.
    public function update(Request $request, Role $role): RedirectResponse
    {
        abort_if($role->owner_id !== null, 403, 'Only global roles can be managed here.');
        abort_if($role->slug === 'super_admin', 403, 'Super Admin role is protected.');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'module_access' => ['present', 'array', 'list', 'max:20'],
            'module_access.*' => ['required', 'distinct', Rule::in(array_keys(Role::MODULES))],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $role->forceFill([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'module_access' => array_values($data['module_access']),
            'is_active' => $role->is_system ? true : (bool) ($data['is_active'] ?? $role->is_active),
        ])->save();


        return back()->with('success', 'Role updated.');
    }

    // Selected platform role delete karta hai.
    public function destroy(Request $request, Role $role): RedirectResponse
    {
        abort_if($role->owner_id !== null, 403);
        abort_if($role->is_system || in_array($role->slug, ['owner', 'super_admin', 'agent', 'viewer'], true), 403, 'System roles cannot be deleted.');

        if ($role->users()->exists()) {
            return back()->withErrors(['role' => 'Reassign users before deleting this role.']);
        }

        DB::transaction(function () use ($role) {
            DB::table('organization_role_permissions')->where('role_id', $role->id)->delete();
            $role->delete();
        });

        return back()->with('success', 'Role deleted.');
    }
}
