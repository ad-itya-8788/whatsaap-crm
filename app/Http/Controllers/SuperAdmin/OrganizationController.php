<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationModuleEntitlement;
use App\Models\PermissionDefinition;
use App\Models\Role;
use App\Models\User;
use App\Services\PlatformPermissionBootstrap;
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
                'filters' => $filters,
                'statuses' => [Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED],
                'organizations' => Inertia::defer(fn () => $organizations->paginate($filters, $filters['per_page'])),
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

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        PlatformPermissionBootstrap::sync();
        $ownerRole = Role::query()->where('slug', 'owner')->whereNull('owner_id')->firstOrFail();

        $organization = DB::transaction(function () use ($data, $ownerRole, $request) {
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


            return $organization;
        });

        return redirect()->route('super-admin.organizations.show', $organization)->with('success', 'Organization created.');
    }

    public function show(Request $request, Organization $organization, OrganizationService $organizations): Response
    {
        try {
            return Inertia::render('SuperAdmin/Organizations/Show', [
                'organization' => $organization,
                'details' => Inertia::defer(fn () => $organizations->show($organization)),
                'entitlements' => Inertia::defer(fn () => $this->entitlementsPayload($organization), 'permissions'),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function update(Request $request, Organization $organization): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'status' => ['required', Rule::in([Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED])],
            'suspended_reason' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($organization, $data): void {
            $organization = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $changed = $organization->status !== $data['status'];
            $organization->forceFill([
                'name' => $data['name'],
                'status' => $data['status'],
                'suspended_at' => $data['status'] === Organization::STATUS_SUSPENDED ? ($organization->suspended_at ?? now()) : null,
                'suspended_reason' => $data['status'] === Organization::STATUS_SUSPENDED ? ($data['suspended_reason'] ?? null) : null,
            ])->save();


            if ($changed) {
                $organization->ownerUser()->update(['is_active' => $data['status'] === Organization::STATUS_ACTIVE]);
            }
        });


        return back()->with('success', 'Organization updated.');
    }

    public function updateEntitlements(Request $request, Organization $organization): RedirectResponse
    {
        $data = $request->validate([
            'permission_ids' => ['required', 'array', 'min:1'],
            'permission_ids.*' => ['integer', 'distinct', Rule::exists('permission_definitions', 'id')->where('is_active', true)],
        ]);

        PlatformPermissionBootstrap::sync();
        $ids = collect($data['permission_ids'])->map(fn ($id) => (int) $id)->unique()->values();

        DB::transaction(function () use ($organization, $ids, $request) {
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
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
            $this->backfillOwnerRolePermissions($organization);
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
}
