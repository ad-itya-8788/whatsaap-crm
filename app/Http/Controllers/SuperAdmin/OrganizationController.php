<?php

// Ye controller Super Admin ke organization pages aur workspace updates handle karta hai.
namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationModuleEntitlement;
use App\Models\PermissionDefinition;
use App\Models\Role;
use App\Models\User;
use App\Services\PlatformPermissionBootstrap;
use App\Services\PermissionCatalog;
use App\Services\SuperAdmin\OrganizationService;
use App\Support\BackendExceptionLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationController extends Controller
{
    // Organizations page ke liye filters validate karke workspace list fetch karta hai.
    public function index(Request $request, OrganizationService $organizations): Response
    {
        try {
            $dates = $request->validate([
                'from' => ['nullable', 'date_format:Y-m-d'],
                'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            ]);
            $filters = $dates + [
                'status' => $request->string('status')->toString(),
                'per_page' => min(max($request->integer('per_page', 20), 10), 50),
            ];

            return Inertia::render('SuperAdmin/Organizations/Index', [
                'filters' => $filters,
                'statuses' => [Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED, Organization::STATUS_ARCHIVED],
                'organizations' => Inertia::defer(fn () => $organizations->paginate($filters, $filters['per_page'])),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Nayi organization banane ka form dikhata hai.
    public function create(): Response
    {
        return Inertia::render('SuperAdmin/Organizations/Create');
    }

    // Owner, organization aur default permissions ek transaction mein save karta hai.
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

        Log::info('super_admin.organization_created', ['actor_id' => $request->user()->id, 'organization_id' => $organization->id]);

        return redirect()->route('super-admin.organizations.show', $organization)->with('success', 'Organization created.');
    }

    // Overview page ke liye CRM stats aur WhatsApp details fetch karta hai.
    public function show(Request $request, Organization $organization, OrganizationService $organizations, \App\Services\SuperAdmin\WhatsAppDiagnostics $diagnostics): Response
    {
        try {
            $days = $request->integer('days', 30);
            $days = in_array($days, [7, 14, 30], true) ? $days : 30;
            return Inertia::render('SuperAdmin/Organizations/Show', [
                'organization' => $organization->only(['id', 'name', 'created_at']),
                'organizationContext' => $organizations->context($organization),
                'days' => $days,
                'details' => Inertia::defer(fn () => $organizations->overview($organization, $days)),
                'whatsapp' => Inertia::defer(fn () => $diagnostics->snapshot($organization, $diagnostics->configuration($organization)), 'whatsapp'),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Settings page par selected organization ki details dikhata hai.
    public function workspaceSettings(Organization $organization, OrganizationService $organizations): Response
    {
        return Inertia::render('SuperAdmin/Organizations/Settings', [
            'organizationContext' => $organizations->context($organization),
            'organization' => $organization->only(['id', 'name', 'status', 'suspended_at', 'suspended_reason']),
        ]);
    }

    // Selected workspace ke roles, permissions ya invitations dikhata hai.
    public function access(Request $request, Organization $organization, OrganizationService $organizations): Response
    {
        $tab = $request->route('tab');
        $roles = [];
        $definitions = [];
        if ($tab === 'roles') {
            $roles = Role::query()->where(fn ($query) => $query->where('owner_id', $organization->owner_user_id)
                ->orWhere(fn ($shared) => $shared->whereNull('owner_id')->whereIn('slug', ['agent', 'viewer'])))
                ->orderBy('name')->paginate(25, ['id', 'name', 'slug', 'module_access', 'owner_id', 'is_active']);
            $definitions = PermissionCatalog::definitionsForOrganization($organization->id);
            $effective = PermissionCatalog::actionsForRoles($roles->getCollection(), $organization->id, $definitions);
            $roles->through(fn (Role $role) => $role->toArray() + [
                'permission_ids' => $definitions->filter(fn ($definition) =>
                    in_array($definition->action_key, $effective[$role->id][$definition->module_key] ?? [], true))
                    ->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ]);
        }

        return Inertia::render('SuperAdmin/Organizations/Access', [
            'organizationContext' => $organizations->context($organization),
            'tab' => $tab,
            'roles' => $roles,
            'definitions' => $definitions,
            'invitations' => $tab === 'invitations' ? DB::table('account_invitations')
                ->where('owner_id', $organization->owner_user_id)->orderByDesc('id')
                ->paginate(25, ['id', 'label', 'role', 'expires_at', 'accepted_at']) : null,
            'entitlements' => in_array($tab, ['permissions', 'module-access'], true) ? $this->entitlementsPayload($organization) : null,
        ]);
    }

    // Organization ka naam aur status save karke owner access sync karta hai.
    public function update(Request $request, Organization $organization): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required_without:status', 'string', 'max:120'],
            'status' => ['required_without:name', Rule::in([Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED, Organization::STATUS_ARCHIVED])],
            'suspended_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $changed = DB::transaction(function () use ($organization, $data): bool {
            $organization = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $status = $data['status'] ?? $organization->status;
            $changed = $organization->status !== $status;
            $organization->forceFill([
                'name' => $data['name'] ?? $organization->name,
                'status' => $status,
                'suspended_at' => $status !== Organization::STATUS_ACTIVE ? ($organization->suspended_at ?? now()) : null,
                'suspended_reason' => $status !== Organization::STATUS_ACTIVE
                    ? ($data['suspended_reason'] ?? $organization->suspended_reason) : null,
            ])->save();


            if ($changed) {
                $organization->ownerUser()->update(['is_active' => $status === Organization::STATUS_ACTIVE]);
            }
            return $changed;
        });

        if ($changed) {
            Log::info('super_admin.organization_status_changed', [
                'actor_id' => $request->user()->id, 'organization_id' => $organization->id, 'status' => $data['status'],
            ]);
        }

        return back()->with('success', 'Organization updated.');
    }

    // Organization ke allowed permissions save karta hai aur purane role grants hatata hai.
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

        Log::info('super_admin.organization_entitlements_updated', [
            'actor_id' => $request->user()->id, 'organization_id' => $organization->id, 'permission_count' => $ids->count(),
        ]);

        return back()->with('success', 'Organization entitlements updated.');
    }

    // Nayi organization ko sabhi active permissions deta hai.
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

    // Owner role ko organization mein allowed permissions deta hai.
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

    // Module Access page ko available aur selected permissions deta hai.
    private function entitlementsPayload(Organization $organization): array
    {
        $definitions = \App\Services\PermissionCatalog::definitions();
        $selected = OrganizationModuleEntitlement::query()->where('organization_id', $organization->id)->pluck('permission_definition_id')->map(fn ($id) => (int) $id)->all();
        return [
            'selected_permission_ids' => $selected,
            'definitions' => $definitions,
        ];
    }
}
