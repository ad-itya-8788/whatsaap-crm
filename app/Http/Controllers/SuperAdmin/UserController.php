<?php

// Ye Super Admin ke user management, sessions aur password reset actions handle karta hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\PlatformPermissionBootstrap;
use App\Support\BackendExceptionLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    // Super Admin ke liye user list dikhata hai.
    public function index(Request $request, ?Organization $organization = null): Response
    {
        try {
            $filters = [
                'organization_id' => $organization?->id ?? ($request->integer('organization_id') ?: null),
                'role' => $request->string('role')->toString(),
                'status' => $request->string('status')->toString(),
                'per_page' => min(max($request->integer('per_page', 20), 10), 50),
            ];

            return Inertia::render('SuperAdmin/Users/Index', [
                'organizationContext' => $organization ? app(\App\Services\SuperAdmin\OrganizationService::class)->context($organization) : null,
                'filters' => $filters,
                'roles' => $organization
                    ? $this->memberRoles((int) $organization->owner_user_id)->get(['id', 'name', 'slug'])
                    : Role::query()->whereNull('owner_id')->orderBy('name')->get(['id', 'name', 'slug']),
                'organizations' => Organization::query()->whereKey($filters['organization_id'])->get(['id', 'name']),
                'users' => Inertia::defer(fn () => $this->paginateUsers($filters)),
                'summary' => $organization ? null : Inertia::defer(fn () => [
                    'total' => User::query()->count(),
                    'active' => User::query()->where('is_active', true)->count(),
                    'inactive' => User::query()->where('is_active', false)->count(),
                    'super_admins' => User::query()->whereHas('assignedRole', fn ($role) => $role->where('slug', 'super_admin'))->count(),
                ]),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Scope aur filters ke hisaab se users paginate karta hai.
    private function paginateUsers(array $filters): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $query = User::query()
            ->select(['id', 'name', 'email', 'role_id', 'owner_id', 'is_active', 'created_at', 'last_seen_at'])
            ->with('assignedRole:id,name,slug,module_access');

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

        return $users;
    }

    // Naya workspace member banane ka form dikhata hai.
    public function create(?Organization $organization = null): Response
    {
        PlatformPermissionBootstrap::sync();
        return Inertia::render('SuperAdmin/Users/Create', [
            'organizationContext' => $organization ? app(\App\Services\SuperAdmin\OrganizationService::class)->context($organization) : null,
            'roles' => $organization
                ? $this->memberRoles((int) $organization->owner_user_id)->get(['id', 'name', 'slug'])
                : Role::query()->whereNull('owner_id')->whereIn('slug', ['agent', 'viewer'])->where('is_active', true)->orderBy('name')->get(['id', 'name', 'slug']),
            'organizations' => Organization::query()->where('status', Organization::STATUS_ACTIVE)
                ->when($organization, fn ($query) => $query->whereKey($organization->id))->orderBy('id')->paginate(25, ['id', 'name', 'owner_user_id', 'status'], 'org_page'),
        ]);
    }

    // Selected workspace mein member save karta hai.
    public function store(Request $request, ?Organization $organization = null): RedirectResponse
    {
        $scoped = $organization !== null;
        if ($scoped) {
            $request->merge(['organization_id' => $organization->id]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'role_id' => ['required', 'integer'],
            'organization_id' => ['required', 'integer', Rule::exists('organizations', 'id')->where('status', Organization::STATUS_ACTIVE)],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $organization = Organization::query()->findOrFail($data['organization_id']);
        $roles = $scoped ? $this->memberRoles((int) $organization->owner_user_id)
            : Role::query()->whereNull('owner_id')->where('is_active', true)->whereIn('slug', ['agent', 'viewer']);
        $role = $roles->find($data['role_id']);
        if (! $role) {
            throw \Illuminate\Validation\ValidationException::withMessages(['role_id' => 'Choose an active role for this organization.']);
        }

        $user = User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'password' => Hash::make($data['password']),
            'role_id' => $role->id,
            'owner_id' => $organization->owner_user_id,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'email_verified_at' => now(),
        ]);


        return ($scoped
            ? redirect()->route('super-admin.organization.users.show', [$organization, $user])
            : redirect()->route('super-admin.users.show', $user))->with('success', 'User created.');
    }

    // Selected workspace member ki details dikhata hai.
    public function showWorkspaceMember(Request $request, Organization $organization, User $user): Response
    {
        abort_unless($user->id === $organization->owner_user_id || $user->owner_id === $organization->owner_user_id, 404);

        return $this->show($request, $user)->with('organizationContext', app(\App\Services\SuperAdmin\OrganizationService::class)->context($organization));
    }

    // User ki admin details fetch karta hai.
    public function show(Request $request, User $user): Response
    {
        try {
            PlatformPermissionBootstrap::sync();
            $user->loadMissing(['assignedRole:id,name,slug,module_access', 'owner:id,name,email']);
            $ownerId = $user->owner_id ?: ($user->isOwner() ? $user->id : null);
            $organization = $ownerId ? Organization::query()->where('owner_user_id', $ownerId)->first() : null;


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
                'organization' => $organization?->only(['id', 'name', 'status']),
                'canRevokeSessions' => $organization !== null && ! $user->isSuperAdmin() && config('session.driver') === 'database',
                'roles' => $organization && ! $user->isOwner() && ! $user->isSuperAdmin()
                    ? $this->memberRoles((int) $organization->owner_user_id)->get(['id', 'name', 'slug'])
                    : [],

            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // User ki details, role aur access update karta hai.
    public function update(Request $request, User $user): RedirectResponse
    {
        abort_if($user->isSuperAdmin() || $user->isOwner(), 403);
        $organization = Organization::query()->where('owner_user_id', $user->owner_id)->firstOrFail();
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role_id' => ['required', 'integer'],
            'is_active' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($user, $organization, $data): void {
            $organization = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $member = User::query()->where('owner_id', $organization->owner_user_id)->lockForUpdate()->findOrFail($user->id);
            abort_if($member->isOwner() || $member->isSuperAdmin(), 403);
            $role = $this->memberRoles((int) $organization->owner_user_id)->find($data['role_id']);
            if (! $role) {
                throw \Illuminate\Validation\ValidationException::withMessages(['role_id' => 'Choose an active role for this organization.']);
            }
            if ($data['is_active'] && $organization->status !== Organization::STATUS_ACTIVE) {
                throw \Illuminate\Validation\ValidationException::withMessages(['is_active' => 'Reactivate the organization first.']);
            }

            $member->fill([
                'role_id' => $role->id,
                'is_active' => $data['is_active'],
                'name' => $data['name'] ?? $member->name,
                'email' => isset($data['email']) ? strtolower($data['email']) : $member->email,
            ]);
            if ($member->isDirty('email')) {
                $member->email_verified_at = null;
            }
            if ($member->isDirty(['role_id', 'is_active', 'email'])) {
                $this->revokeAccess($member);
            } else {
                $member->save();
            }
        });

        return back()->with('success', 'User updated.');
    }

    // Selected user ke sessions revoke karta hai.
    public function revokeSessions(Request $request, User $user): RedirectResponse
    {
        abort_unless(config('session.driver') === 'database', 409, 'This session driver cannot revoke sessions by account.');
        DB::transaction(function () use ($user): void {
            $target = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($target->isSuperAdmin(), 403);
            $this->revokeAccess($target);
        });
        Log::info('super_admin.user_access_revoked', ['actor_id' => $request->user()->id, 'user_id' => $user->id]);

        return back()->with('success', 'Sessions and personal access tokens revoked.');
    }

    // User ke sessions aur tokens hata kar access revoke karta hai.
    private function revokeAccess(User $user): void
    {
        $user->setRememberToken(\Illuminate\Support\Str::random(60));
        $user->save();
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
        $user->tokens()->delete();
    }

    // Selected user ko password reset link bhejta hai.
    public function sendPasswordReset(User $user): RedirectResponse
    {
        abort_unless($user->is_active && ! $user->isSuperAdmin(), 403);
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            return back()->withErrors(['reset' => 'The server email delivery transport is not configured.']);
        }
        try {
            $status = PasswordBroker::sendResetLink(['email' => $user->email]);
        } catch (\Symfony\Component\Mailer\Exception\ExceptionInterface $exception) {
            BackendExceptionLog::write($exception, __METHOD__);

            return back()->withErrors(['reset' => 'The mail transport failed. Check the server mail settings.']);
        }

        return $status === PasswordBroker::RESET_LINK_SENT
            ? back()->with('success', 'Password reset email handed to the mail provider.')
            : back()->withErrors(['reset' => __($status)]);
    }

    // Workspace member ke liye assignable roles fetch karta hai.
    private function memberRoles(int $ownerId): \Illuminate\Database\Eloquent\Builder
    {
        return Role::query()->where('is_active', true)
            ->whereNotIn('slug', ['owner', 'super_admin'])
            ->where(fn ($query) => $query->where('owner_id', $ownerId)
                ->orWhere(fn ($global) => $global->whereNull('owner_id')->whereIn('slug', ['agent', 'viewer'])))
            ->orderBy('name');
    }
}
