<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\PlatformPermissionBootstrap;
use App\Services\SuperAdmin\AuditLogService;
use App\Support\BackendExceptionLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        try {
            $filters = [
                'search' => $request->string('search')->toString(),
                'organization_id' => $request->integer('organization_id') ?: null,
                'role' => $request->string('role')->toString(),
                'status' => $request->string('status')->toString(),
                'per_page' => min(max($request->integer('per_page', 20), 10), 50),
            ];

            $query = User::query()->with(['assignedRole:id,name,slug,module_access', 'owner:id,name,email']);

            if ($filters['search'] !== '') {
                $search = $filters['search'];
                $query->where(fn ($inner) => $inner->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
            }

            if ($filters['organization_id']) {
                $org = Organization::query()->find($filters['organization_id']);
                if ($org) {
                    $ownerId = (int) $org->owner_user_id;
                    $query->where(fn ($inner) => $inner->whereKey($ownerId)->orWhere('owner_id', $ownerId));
                } else {
                    $query->whereRaw('1 = 0');
                }
            }

            if ($filters['role'] !== '') {
                $query->whereHas('assignedRole', fn ($role) => $role->where('slug', $filters['role']));
            }
            if ($filters['status'] === 'active') $query->where('is_active', true);
            if ($filters['status'] === 'inactive') $query->where('is_active', false);

            $users = $query->orderByDesc('id')->paginate($filters['per_page'])->withQueryString();
            $ownerIds = $users->getCollection()->map(fn (User $user) => (int) ($user->owner_id ?: $user->id))->unique()->values()->all();
            $organizations = Organization::query()->whereIn('owner_user_id', $ownerIds)->get(['id', 'name', 'owner_user_id', 'status'])->keyBy('owner_user_id');

            $users->getCollection()->each(function (User $user) use ($organizations): void {
                $organization = $organizations->get((int) ($user->owner_id ?: $user->id));
                $user->setAttribute('organization_id', $organization?->id);
                $user->setAttribute('organization_name', $user->isSuperAdmin() ? 'Platform' : ($organization?->name ?? 'Unassigned'));
                $user->setAttribute('is_super_admin', $user->isSuperAdmin());
                $user->setAttribute('is_owner', $user->isOwner());
                $user->setAttribute('role_slug', $user->isOwner() ? 'owner' : $user->assignedRole?->slug);
                $user->setAttribute('role_label', $user->assignedRole?->name ?? ($user->isOwner() ? 'Owner' : null));
                $user->setAttribute('module_access', $user->allowedModules());
                $user->makeHidden(['password', 'remember_token']);
            });

            return Inertia::render('SuperAdmin/Users/Index', [
                'users' => $users,
                'filters' => $filters,
                'summary' => [
                    'total' => User::query()->count(),
                    'active' => User::query()->where('is_active', true)->count(),
                    'inactive' => User::query()->where('is_active', false)->count(),
                    'super_admins' => User::query()->whereHas('assignedRole', fn ($role) => $role->where('slug', 'super_admin'))->count(),
                ],
                'roles' => Role::query()->whereNull('owner_id')->orderBy('name')->get(['id', 'name', 'slug']),
                'organizations' => Organization::query()->orderBy('name')->get(['id', 'name', 'owner_user_id']),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function create(): Response
    {
        PlatformPermissionBootstrap::sync();
        return Inertia::render('SuperAdmin/Users/Create', [
            'roles' => Role::query()->whereNull('owner_id')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'slug']),
            'organizations' => Organization::query()->with('ownerUser:id,name,email')->orderBy('name')->get(['id', 'name', 'owner_user_id', 'status']),
        ]);
    }

    public function store(Request $request, AuditLogService $auditLogs): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')->whereNull('owner_id')->where('is_active', true)],
            'organization_id' => ['nullable', 'integer', Rule::exists('organizations', 'id')],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $role = Role::query()->whereNull('owner_id')->findOrFail($data['role_id']);
        $organization = !empty($data['organization_id']) ? Organization::query()->findOrFail($data['organization_id']) : null;

        if ($role->slug === 'super_admin') {
            $organization = null;
        } elseif (! $organization) {
            return back()->withErrors(['organization_id' => 'Select an organization for non-super-admin users.']);
        }

        $ownerId = null;
        if ($role->slug !== 'super_admin' && $role->slug !== 'owner') {
            $ownerId = $organization?->owner_user_id;
        }
        if ($role->slug === 'owner' && $organization) {
            // transfer-like creation not supported; owner is created via organization
            return back()->withErrors(['role_id' => 'Organization owner is created with the organization. Assign another global role.']);
        }

        $user = User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'password' => Hash::make($data['password']),
            'role_id' => $role->id,
            'owner_id' => $ownerId,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'email_verified_at' => now(),
        ]);

        $auditLogs->record($request->user(), 'user.create', [
            'organization_id' => $organization?->id,
            'target_type' => 'user',
            'target_id' => $user->id,
            'metadata' => ['email' => $user->email, 'role' => $role->slug],
            'ip_address' => $request->ip(),
        ]);

        return redirect()->route('super-admin.users.show', $user)->with('success', 'User created.');
    }

    public function show(Request $request, User $user, AuditLogService $auditLogs): Response
    {
        try {
            PlatformPermissionBootstrap::sync();
            $user->loadMissing(['assignedRole:id,name,slug,module_access', 'owner:id,name,email']);
            $ownerId = $user->owner_id ?: ($user->isOwner() ? $user->id : null);
            $organization = $ownerId ? Organization::query()->where('owner_user_id', $ownerId)->first() : null;

            if ($organization) {
                $auditLogs->record($request->user(), 'user.view', [
                    'organization_id' => $organization->id,
                    'target_type' => 'user',
                    'target_id' => $user->id,
                    'metadata' => ['user_email' => $user->email, 'organization_name' => $organization->name],
                    'ip_address' => $request->ip(),
                ]);
            }

            return Inertia::render('SuperAdmin/Users/Show', [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_active' => (bool) $user->is_active,
                    'is_owner' => $user->isOwner(),
                    'is_super_admin' => $user->isSuperAdmin(),
                    'email_verified_at' => $user->email_verified_at,
                    'last_seen_at' => $user->last_seen_at,
                    'created_at' => $user->created_at,
                    'role_id' => $user->role_id,
                    'role' => $user->isOwner() ? 'owner' : $user->assignedRole?->slug,
                    'role_name' => $user->assignedRole?->name ?? ($user->isOwner() ? 'Owner' : null),
                    'module_access' => $user->allowedModules(),
                    'organization_id' => $organization?->id,
                    'organization_name' => $organization?->name,
                ],
                'roles' => Role::query()->whereNull('owner_id')->where('is_active', true)->orderBy('name')->get(['id','name','slug']),
                'organizations' => Organization::query()->orderBy('name')->get(['id','name','owner_user_id']),
                'recent_activity' => $organization ? $auditLogs->forOrganization($organization->id, 10) : collect(),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function update(Request $request, User $user, AuditLogService $auditLogs): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')->whereNull('owner_id')],
            'organization_id' => ['nullable', 'integer', Rule::exists('organizations', 'id')],
            'is_active' => ['required', 'boolean'],
            'password' => ['nullable', 'confirmed', Password::defaults()],
        ]);

        $role = Role::query()->whereNull('owner_id')->findOrFail($data['role_id']);
        $organization = !empty($data['organization_id']) ? Organization::query()->findOrFail($data['organization_id']) : null;
        if ($role->slug !== 'super_admin' && ! $organization && ! $user->isOwner()) {
            return back()->withErrors(['organization_id' => 'Organization is required for workspace users.']);
        }
        if ($user->isOwner() && $role->slug !== 'owner') {
            return back()->withErrors(['role_id' => 'Owner role cannot be changed here. Use ownership transfer in workspace/team flow.']);
        }
        if ($role->slug === 'owner' && ! $user->isOwner()) {
            return back()->withErrors(['role_id' => 'Owner role can only be assigned through organization ownership flow.']);
        }
        if ($user->isSuperAdmin() && $role->slug !== 'super_admin') {
            $other = User::query()->whereHas('assignedRole', fn ($q) => $q->where('slug', 'super_admin'))->where('id', '!=', $user->id)->where('is_active', true)->exists();
            abort_unless($other, 422, 'At least one active Super Admin is required.');
        }
        if ($user->isSuperAdmin() && ! $data['is_active']) {
            $other = User::query()->whereHas('assignedRole', fn ($q) => $q->where('slug', 'super_admin'))->where('id', '!=', $user->id)->where('is_active', true)->exists();
            abort_unless($other, 422, 'Cannot deactivate the last active Super Admin.');
        }

        $before = $user->only(['name','email','role_id','owner_id','is_active']);
        $ownerId = $user->owner_id;
        if ($role->slug === 'super_admin') {
            $ownerId = null;
            $organization = null;
        } elseif ($role->slug !== 'owner') {
            $ownerId = $organization?->owner_user_id;
        }

        $user->fill([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'role_id' => $role->id,
            'owner_id' => $ownerId,
            'is_active' => (bool) $data['is_active'],
        ]);
        if (! empty($data['password'])) {
            $user->password = Hash::make($data['password']);
            $user->setRememberToken(\Illuminate\Support\Str::random(60));
        }
        $user->save();

        if (! $user->is_active || ! empty($data['password'])) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->tokens()->delete();
        }

        $auditLogs->record($request->user(), 'user.update', [
            'organization_id' => $organization?->id,
            'target_type' => 'user',
            'target_id' => $user->id,
            'metadata' => ['before' => $before, 'after' => $user->only(['name','email','role_id','owner_id','is_active']), 'password_reset' => !empty($data['password'])],
            'ip_address' => $request->ip(),
        ]);

        return back()->with('success', 'User updated.');
    }
}
