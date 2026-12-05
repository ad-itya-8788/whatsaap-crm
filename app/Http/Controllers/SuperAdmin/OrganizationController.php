<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationModuleEntitlement;
use App\Models\PermissionDefinition;
use App\Models\Role;
use App\Models\User;
use App\Services\PlatformPermissionBootstrap;
use App\Services\SuperAdmin\AuditLogService;
use App\Services\SuperAdmin\OrganizationService;
use App\Support\BackendExceptionLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationController extends Controller
{
    public function index(Request $request, OrganizationService $organizations): Response
    {
        try {
            $filters = [
                'search' => $request->string('search')->toString(),
                'status' => $request->string('status')->toString(),
                'per_page' => min(max($request->integer('per_page', 20), 10), 50),
            ];

            return Inertia::render('SuperAdmin/Organizations/Index', [
                'organizations' => $organizations->paginate($filters, $filters['per_page']),
                'filters' => $filters,
                'statuses' => [Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED],
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function create(): Response
    {
        return Inertia::render('SuperAdmin/Organizations/Create');
    }

    public function store(Request $request, AuditLogService $auditLogs): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        PlatformPermissionBootstrap::sync();
        $ownerRole = Role::query()->where('slug', 'owner')->whereNull('owner_id')->firstOrFail();

        $organization = DB::transaction(function () use ($data, $ownerRole, $request, $auditLogs) {
            $owner = User::create([
                'name' => $data['owner_name'],
                'email' => strtolower($data['owner_email']),
                'password' => Hash::make($data['password']),
                'role_id' => $ownerRole->id,
                'owner_id' => null,
                'is_active' => true,
                'email_verified_at' => now(),
            ]);

            $organization = Organization::create([
                'owner_user_id' => $owner->id,
                'name' => $data['name'],
                'status' => Organization::STATUS_ACTIVE,
            ]);

            $this->grantAllEntitlements($organization->id, $request->user()->id);
            $this->backfillOwnerRolePermissions($organization);

            $auditLogs->record($request->user(), 'organization.create', [
                'organization_id' => $organization->id,
                'target_type' => 'organization',
                'target_id' => $organization->id,
                'metadata' => ['name' => $organization->name, 'owner_user_id' => $owner->id, 'owner_email' => $owner->email],
                'ip_address' => $request->ip(),
            ]);

            return $organization;
        });

        return redirect()->route('super-admin.organizations.show', $organization)->with('success', 'Organization created.');
    }

    public function show(Request $request, Organization $organization, OrganizationService $organizations, AuditLogService $auditLogs): Response
    {
        try {
            PlatformPermissionBootstrap::sync();
            $auditLogs->record($request->user(), 'organization.view', [
                'organization_id' => $organization->id,
                'target_type' => 'organization',
                'target_id' => $organization->id,
                'metadata' => ['organization_name' => $organization->name, 'owner_user_id' => $organization->owner_user_id],
                'ip_address' => $request->ip(),
            ]);

            $payload = $organizations->show($organization);
            $payload['entitlements'] = $this->entitlementsPayload($organization);
            $payload['global_roles'] = Role::query()->whereNull('owner_id')->where('slug', '!=', 'super_admin')->orderBy('name')->get(['id','name','slug','description','is_active']);
            $payload['role_permissions'] = $this->rolePermissionsPayload($organization);
            return Inertia::render('SuperAdmin/Organizations/Show', $payload);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function update(Request $request, Organization $organization, AuditLogService $auditLogs): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'status' => ['required', Rule::in([Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED])],
            'suspended_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $before = $organization->only(['name', 'status', 'suspended_reason']);
        $organization->forceFill([
            'name' => $data['name'],
            'status' => $data['status'],
            'suspended_at' => $data['status'] === Organization::STATUS_SUSPENDED ? now() : null,
            'suspended_reason' => $data['status'] === Organization::STATUS_SUSPENDED ? ($data['suspended_reason'] ?: null) : null,
        ])->save();

        $organization->ownerUser()->update(['is_active' => $data['status'] === Organization::STATUS_ACTIVE]);

        $auditLogs->record($request->user(), 'organization.update', [
            'organization_id' => $organization->id,
            'target_type' => 'organization',
            'target_id' => $organization->id,
            'metadata' => ['before' => $before, 'after' => $organization->only(['name','status','suspended_reason'])],
            'ip_address' => $request->ip(),
        ]);

        return back()->with('success', 'Organization updated.');
    }

    public function updateEntitlements(Request $request, Organization $organization, AuditLogService $auditLogs): RedirectResponse
    {
        $data = $request->validate([
            'permission_ids' => ['present', 'array'],
            'permission_ids.*' => ['integer', 'distinct', Rule::exists('permission_definitions', 'id')->where('is_active', true)],
        ]);

        PlatformPermissionBootstrap::sync();
        $ids = collect($data['permission_ids'])->map(fn ($id) => (int) $id)->unique()->values();

        DB::transaction(function () use ($organization, $ids, $request, $auditLogs) {
            OrganizationModuleEntitlement::query()->where('organization_id', $organization->id)
                ->whereNotIn('permission_definition_id', $ids->all())->delete();

            $now = now();
            $rows = $ids->map(fn ($id) => [
                'organization_id' => $organization->id,
                'permission_definition_id' => $id,
                'granted_by_user_id' => $request->user()->id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('organization_module_entitlements')->upsert($chunk, ['organization_id', 'permission_definition_id'], ['granted_by_user_id', 'updated_at']);
            }

            // Remove role assignments that are no longer entitled.
            DB::table('organization_role_permissions')
                ->where('organization_id', $organization->id)
                ->whereNotIn('permission_definition_id', $ids->all())
                ->delete();

            $auditLogs->record($request->user(), 'organization.entitlements.update', [
                'organization_id' => $organization->id,
                'target_type' => 'organization',
                'target_id' => $organization->id,
                'metadata' => ['permission_ids' => $ids->all(), 'count' => $ids->count()],
                'ip_address' => $request->ip(),
            ]);
        });

        return back()->with('success', 'Organization entitlements updated.');
    }

    private function grantAllEntitlements(int $organizationId, ?int $actorId): void
    {
        $now = now();
        $rows = PermissionDefinition::query()->where('is_active', true)->pluck('id')->map(fn ($id) => [
            'organization_id' => $organizationId,
            'permission_definition_id' => $id,
            'granted_by_user_id' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('organization_module_entitlements')->insertOrIgnore($chunk);
        }
    }

    private function backfillOwnerRolePermissions(Organization $organization): void
    {
        $ownerRole = Role::query()->whereNull('owner_id')->where('slug', 'owner')->first();
        if (! $ownerRole) return;
        $entitled = OrganizationModuleEntitlement::query()->where('organization_id', $organization->id)->pluck('permission_definition_id');
        $now = now();
        $rows = $entitled->map(fn ($pid) => [
            'organization_id' => $organization->id,
            'role_id' => $ownerRole->id,
            'permission_definition_id' => $pid,
            'assigned_by_user_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('organization_role_permissions')->insertOrIgnore($chunk);
        }
    }

    private function entitlementsPayload(Organization $organization): array
    {
        $definitions = PermissionDefinition::query()->where('is_active', true)->orderBy('sort_order')->get();
        $selected = OrganizationModuleEntitlement::query()->where('organization_id', $organization->id)->pluck('permission_definition_id')->map(fn ($id) => (int) $id)->all();
        return [
            'selected_permission_ids' => $selected,
            'definitions' => $definitions,
        ];
    }

    private function rolePermissionsPayload(Organization $organization): array
    {
        $entitled = OrganizationModuleEntitlement::query()->where('organization_id', $organization->id)->pluck('permission_definition_id');
        $rows = DB::table('organization_role_permissions')
            ->where('organization_id', $organization->id)
            ->whereIn('permission_definition_id', $entitled->all())
            ->get(['role_id', 'permission_definition_id']);
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->role_id][] = (int) $row->permission_definition_id;
        }
        return $map;
    }
}
