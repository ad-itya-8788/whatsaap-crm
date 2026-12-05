<?php

// Ye Super Admin organization listing aur detail ka read-only controller hai.
// Detail view par cross-organization access audit log hota hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\SuperAdmin\AuditLogService;
use App\Services\SuperAdmin\OrganizationService;
use App\Support\BackendExceptionLog;
use Illuminate\Http\Request;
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
                'statuses' => [
                    Organization::STATUS_ACTIVE,
                    Organization::STATUS_SUSPENDED,
                ],
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function show(
        Request $request,
        Organization $organization,
        OrganizationService $organizations,
        AuditLogService $auditLogs,
    ): Response {
        try {
            $auditLogs->record($request->user(), 'organization.view', [
                'organization_id' => $organization->id,
                'target_type' => 'organization',
                'target_id' => $organization->id,
                'metadata' => [
                    'organization_name' => $organization->name,
                    'owner_user_id' => $organization->owner_user_id,
                ],
                'ip_address' => $request->ip(),
            ]);

            return Inertia::render('SuperAdmin/Organizations/Show', $organizations->show($organization));
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
