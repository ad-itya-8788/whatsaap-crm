<?php

// Ye service platform-wide dashboard metrics read-only aggregate karti hai.
// Har aggregate query explicit owner_id/organization mapping use karti hai aur koi secret expose nahi karti.

namespace App\Services\SuperAdmin;

use App\Models\Organization;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    private const CONNECTED_STATUSES = ['connected', 'active', 'verified', 'ok'];

    public function __construct(
        private readonly OrganizationService $organizations,
        private readonly AuditLogService $auditLogs,
    ) {
    }

    public function overview(): array
    {
        $this->organizations->syncRegistry();

        $organizations = DB::table('organizations')
            ->selectRaw(
                'COUNT(*) AS total,
                 SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS active,
                 SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS suspended',
                [Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED],
            )
            ->first();

        $users = DB::table('users')
            ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active')
            ->first();

        $platformAdmins = DB::table('users')
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->where('roles.slug', 'super_admin')
            ->count();

        $whatsapp = DB::table('whatsapp_configs')
            ->selectRaw(
                'COUNT(*) AS total,
                 SUM(CASE WHEN LOWER(status) IN (?, ?, ?, ?) THEN 1 ELSE 0 END) AS connected,
                 SUM(CASE WHEN last_registration_error IS NOT NULL THEN 1 ELSE 0 END) AS errors',
                self::CONNECTED_STATUSES,
            )
            ->first();

        $messages = DB::table('messages')
            ->selectRaw(
                'COUNT(*) AS total,
                 SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS last_30_days',
                [now()->subDays(30)],
            )
            ->first();

        $conversations = DB::table('conversations')
            ->selectRaw(
                'COUNT(*) AS total,
                 SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS open',
                ['open'],
            )
            ->first();

        $contacts = DB::table('contacts')->count();

        $quota = $this->quotaOverview();
        $trend = $this->messageTrend(7);
        $recentOrganizations = Organization::query()
            ->with('ownerUser:id,name,email')
            ->latest('id')
            ->limit(5)
            ->get();

        return [
            'generated_at' => now()->toIso8601String(),
            'organizations' => [
                'total' => (int) ($organizations->total ?? 0),
                'active' => (int) ($organizations->active ?? 0),
                'suspended' => (int) ($organizations->suspended ?? 0),
            ],
            'users' => [
                'total' => (int) ($users->total ?? 0),
                'active' => (int) ($users->active ?? 0),
                'platform_admins' => (int) $platformAdmins,
            ],
            'whatsapp' => [
                'total' => (int) ($whatsapp->total ?? 0),
                'connected' => (int) ($whatsapp->connected ?? 0),
                'errors' => (int) ($whatsapp->errors ?? 0),
            ],
            'messages' => [
                'total' => (int) ($messages->total ?? 0),
                'last_30_days' => (int) ($messages->last_30_days ?? 0),
            ],
            'conversations' => [
                'total' => (int) ($conversations->total ?? 0),
                'open' => (int) ($conversations->open ?? 0),
            ],
            'contacts' => (int) $contacts,
            'quota' => $quota,
            'trend' => $trend,
            'recent_organizations' => $recentOrganizations,
            'recent_activity' => $this->auditLogs->recent(8),
            'integration_errors' => $this->integrationErrors(5),
        ];
    }

    public function quotaOverview(): array
    {
        $quotas = DB::table('organizations')
            ->whereNotNull('message_quota')
            ->pluck('message_quota', 'owner_user_id');

        $ownerIds = $quotas->keys()->map(fn ($id) => (int) $id)->all();
        $usage = $ownerIds === []
            ? collect()
            : DB::table('messages')
                ->whereIn('owner_id', $ownerIds)
                ->selectRaw('owner_id, COUNT(*) AS aggregate')
                ->groupBy('owner_id')
                ->pluck('aggregate', 'owner_id');

        $allocated = 0;
        $used = 0;
        foreach ($quotas as $ownerId => $limit) {
            $allocated += (int) $limit;
            $used += (int) ($usage->get((int) $ownerId) ?? 0);
        }

        return [
            'organizations_with_quota' => $quotas->count(),
            'allocated' => $allocated,
            'used' => $used,
            'remaining' => max(0, $allocated - $used),
            'percent' => $allocated > 0 ? min(100, round(($used / $allocated) * 100, 1)) : null,
        ];
    }

    public function messageTrend(int $days = 7): array
    {
        $days = max(1, min($days, 30));
        $start = now()->subDays($days - 1)->startOfDay();

        $rows = DB::table('messages')
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) AS day, COUNT(*) AS count')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('count', 'day');

        $trend = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $start->copy()->addDays($i)->toDateString();
            $trend[] = ['day' => $day, 'count' => (int) ($rows[$day] ?? 0)];
        }

        return $trend;
    }

    public function integrationErrors(int $limit = 5): array
    {
        return DB::table('whatsapp_configs')
            ->leftJoin('organizations', 'organizations.owner_user_id', '=', 'whatsapp_configs.owner_id')
            ->leftJoin('users', 'users.id', '=', 'whatsapp_configs.owner_id')
            ->whereNotNull('whatsapp_configs.last_registration_error')
            ->select([
                'whatsapp_configs.id',
                'whatsapp_configs.owner_id',
                'whatsapp_configs.phone_number_id',
                'whatsapp_configs.status',
                'whatsapp_configs.last_registration_error',
                'whatsapp_configs.updated_at',
                'organizations.id AS organization_id',
                'organizations.name AS organization_name',
                'users.name AS owner_name',
                'users.email AS owner_email',
            ])
            ->orderByDesc('whatsapp_configs.updated_at')
            ->limit(max(1, min($limit, 25)))
            ->get()
            ->all();
    }
}
