<?php

// Ye Super Admin quotas ka read-only controller hai. Quota values sirf dikhayi jati hain,
// is phase mein edit/suspend jaisi koi write action nahi hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\SuperAdmin\DashboardService;
use App\Services\SuperAdmin\OrganizationService;
use App\Support\BackendExceptionLog;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class QuotaController extends Controller
{
    public function index(
        Request $request,
        OrganizationService $organizations,
        DashboardService $dashboard,
    ): Response {
        try {
            $organizations->syncRegistry();

            $filters = [
                'search' => $request->string('search')->toString(),
                'quota' => $request->string('quota')->toString(),
                'per_page' => min(max($request->integer('per_page', 20), 10), 50),
            ];

            $query = Organization::query()
                ->with('ownerUser:id,name,email')
                ->search($filters['search']);

            if ($filters['quota'] === 'limited') {
                $query->whereNotNull('message_quota');
            } elseif ($filters['quota'] === 'unlimited') {
                $query->whereNull('message_quota');
            }

            $paginator = $query->orderBy('name')->orderBy('id')
                ->paginate($filters['per_page'])
                ->withQueryString();

            $stats = $organizations->statsFor($paginator->getCollection()->pluck('owner_user_id')->all());
            $paginator->getCollection()->each(function (Organization $organization) use ($stats): void {
                $orgStats = $stats[(int) $organization->owner_user_id] ?? ['messages' => 0];
                $used = (int) ($orgStats['messages'] ?? 0);
                $limit = $organization->message_quota;

                $organization->setAttribute('quota_used', $used);
                $organization->setAttribute('quota_remaining', $limit === null ? null : max(0, (int) $limit - $used));
                $organization->setAttribute(
                    'quota_percent',
                    $limit === null ? null : min(100, round(($used / max(1, (int) $limit)) * 100, 1)),
                );
            });

            return Inertia::render('SuperAdmin/Quotas/Index', [
                'organizations' => $paginator,
                'filters' => $filters,
                'summary' => $dashboard->quotaOverview(),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
