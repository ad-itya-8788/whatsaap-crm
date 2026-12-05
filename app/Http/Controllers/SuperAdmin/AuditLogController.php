<?php

// Ye Super Admin audit log ka read-only controller hai. Cross-organization access
// aur sensitive actions yahan filter/paginate ho kar dikhte hain.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\SuperAdmin\AuditLogService;
use App\Services\SuperAdmin\OrganizationService;
use App\Support\BackendExceptionLog;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AuditLogController extends Controller
{
    public function __construct(private readonly OrganizationService $organizations)
    {
    }

    public function index(Request $request, AuditLogService $auditLogs): Response
    {
        try {
            $this->organizations->syncRegistry();

            $filters = [
                'search' => $request->string('search')->toString(),
                'action' => $request->string('action')->toString(),
                'organization_id' => $request->integer('organization_id') ?: null,
                'from' => $request->date('from')?->toDateString(),
                'to' => $request->date('to')?->toDateString(),
                'per_page' => min(max($request->integer('per_page', 25), 10), 100),
            ];

            return Inertia::render('SuperAdmin/AuditLogs/Index', [
                'logs' => $auditLogs->paginate($filters, $filters['per_page']),
                'filters' => $filters,
                'actions' => $auditLogs->actions(),
                'organizations' => Organization::query()->orderBy('name')->get(['id', 'name']),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
