<?php

// Ye Super Admin user/role read-only controller hai. Organization admin/agent flows
// existing CRM UserController se hi chalte hain; yahan sirf platform-wide view hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\SuperAdmin\AuditLogService;
use App\Services\SuperAdmin\OrganizationService;
use App\Support\BackendExceptionLog;
use Illuminate\Http\Request;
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

            $organization = $filters['organization_id']
                ? Organization::query()->find($filters['organization_id'])
                : null;

            $query = User::query()->with([
                'assignedRole:id,name,slug,module_access',
                'owner:id,name,email',
            ]);

            if ($filters['search'] !== '') {
                $search = $filters['search'];
                $query->where(fn ($inner) => $inner
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%"));
            }

            if ($filters['organization_id']) {
                if ($organization) {
                    $ownerId = (int) $organization->owner_user_id;
                    $query->where(fn ($inner) => $inner->whereKey($ownerId)->orWhere('owner_id', $ownerId));
                } else {
                    $query->whereRaw('1 = 0');
                }
            }

            if ($filters['role'] !== '') {
                $query->whereHas('assignedRole', fn ($role) => $role->where('slug', $filters['role']));
            }

            if ($filters['status'] === 'active') {
                $query->where('is_active', true);
            } elseif ($filters['status'] === 'inactive') {
                $query->where('is_active', false);
            }

            $users = $query->orderBy('id')->paginate($filters['per_page'])->withQueryString();

            $ownerIds = $users->getCollection()
                ->map(fn (User $user) => (int) ($user->owner_id ?: $user->id))
                ->unique()
                ->values()
                ->all();

            $organizations = Organization::query()
                ->whereIn('owner_user_id', $ownerIds)
                ->get(['id', 'name', 'owner_user_id', 'status'])
                ->keyBy('owner_user_id');

            $users->getCollection()->each(function (User $user) use ($organizations): void {
                $organization = $organizations->get((int) ($user->owner_id ?: $user->id));
                $user->setAttribute('organization_id', $organization?->id);
                $user->setAttribute(
                    'organization_name',
                    $user->isSuperAdmin() ? 'Platform' : ($organization?->name ?? 'Unassigned'),
                );
                $user->setAttribute('is_super_admin', $user->isSuperAdmin());
                $user->setAttribute('is_owner', $user->isOwner());
                $user->setAttribute('role_slug', $user->isOwner() ? 'owner' : $user->assignedRole?->slug);
                $user->setAttribute(
                    'role_label',
                    $user->assignedRole?->name ?? ($user->isOwner() ? 'Owner' : null),
                );
                $user->setAttribute('module_access', $user->allowedModules());
                $user->makeHidden(['role_id', 'owner_id', 'password', 'remember_token']);
            });

            return Inertia::render('SuperAdmin/Users/Index', [
                'users' => $users,
                'filters' => $filters,
                'summary' => [
                    'total' => User::query()->count(),
                    'active' => User::query()->where('is_active', true)->count(),
                    'inactive' => User::query()->where('is_active', false)->count(),
                    'super_admins' => User::query()
                        ->whereHas('assignedRole', fn ($role) => $role->where('slug', 'super_admin'))
                        ->count(),
                ],
                'roles' => Role::query()->orderBy('name')->get(['id', 'name', 'slug']),
                'organizations' => Organization::query()->orderBy('name')->get(['id', 'name']),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function show(
        Request $request,
        User $user,
        OrganizationService $organizations,
        AuditLogService $auditLogs,
    ): Response {
        try {
            $user->loadMissing([
                'assignedRole:id,name,slug,module_access',
                'owner:id,name,email',
            ]);

            $ownerId = $user->owner_id ?: ($user->isOwner() ? $user->id : null);
            $organization = $ownerId
                ? Organization::query()->where('owner_user_id', $ownerId)->first()
                : null;

            if ($organization) {
                $auditLogs->record($request->user(), 'user.view', [
                    'organization_id' => $organization->id,
                    'target_type' => 'user',
                    'target_id' => $user->id,
                    'metadata' => [
                        'user_email' => $user->email,
                        'organization_name' => $organization->name,
                    ],
                    'ip_address' => $request->ip(),
                ]);
            }

            $role = $user->isOwner() ? 'owner' : $user->assignedRole?->slug;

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
                    'role' => $role,
                    'role_name' => $user->assignedRole?->name ?? ($user->isOwner() ? 'Owner' : null),
                    'module_access' => $user->allowedModules(),
                ],
                'organization' => $organization,
                'organization_stats' => $organization
                    ? ($organizations->statsFor([(int) $organization->owner_user_id])[(int) $organization->owner_user_id] ?? null)
                    : null,
                'recent_activity' => $organization
                    ? $auditLogs->forOrganization($organization->id, 10)
                    : collect(),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
