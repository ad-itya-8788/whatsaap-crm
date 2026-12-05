<?php

// Ye Super Admin settings ka read-only controller hai. Sirf platform/configuration
// ka overview dikhta hai; koi secret ya edit action expose nahi hota.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Services\SuperAdmin\OrganizationService;
use App\Support\BackendExceptionLog;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function __construct(private readonly OrganizationService $organizations)
    {
    }

    public function index(): Response
    {
        try {
            $this->organizations->syncRegistry();

            $roles = Role::query()
                ->select(['id', 'name', 'slug', 'module_access', 'owner_id'])
                ->orderBy('name')
                ->get()
                ->map(fn (Role $role) => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'slug' => $role->slug,
                    'is_global' => $role->owner_id === null,
                    'module_access' => $role->module_access ?? [],
                ]);

            return Inertia::render('SuperAdmin/Settings/Index', [
                'platform' => [
                    'app_name' => config('app.name'),
                    'branding_name' => config('branding.name'),
                    'environment' => config('app.env'),
                    'debug' => (bool) config('app.debug'),
                    'timezone' => config('app.timezone'),
                    'url' => config('app.url'),
                    'realtime_enabled' => config('broadcasting.default') === 'reverb',
                    'modules' => Role::MODULES,
                ],
                'counts' => [
                    'roles' => DB::table('roles')->count(),
                    'global_roles' => DB::table('roles')->whereNull('owner_id')->count(),
                    'organizations' => DB::table('organizations')->count(),
                    'users' => DB::table('users')->count(),
                ],
                'roles' => $roles,
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
