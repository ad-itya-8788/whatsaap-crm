<?php

namespace App\Services\SuperAdmin;

use App\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardService
{
    private const CONNECTED_STATUSES = ['connected', 'active', 'verified', 'ok'];

    public function __construct(
        private readonly OrganizationService $organizations,
    ) {
    }

    public function overview(): array
    {
        $this->organizations->syncRegistry();

        $organizations = DB::table('organizations')
            ->selectRaw(
                'COUNT(*) AS total,
                 SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS active,
                 SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS suspended,
                 SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS archived',
                [Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED, Organization::STATUS_ARCHIVED],
            )
            ->first();

        $users = DB::table('users')
            ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN is_active THEN 1 ELSE 0 END) AS active')
            ->first();

        $platformAdmins = DB::table('users')
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->where('roles.slug', 'super_admin')
            ->count();

        $whatsapp = DB::table('whatsapp_configs')->whereIn('owner_id', Organization::query()->select('owner_user_id'))
            ->selectRaw(
                'COUNT(*) AS total,
                 SUM(CASE WHEN LOWER(status) IN (?, ?, ?, ?) THEN 1 ELSE 0 END) AS connected,
                 SUM(CASE WHEN last_registration_error IS NOT NULL THEN 1 ELSE 0 END) AS errors',
                self::CONNECTED_STATUSES,
            )
            ->first();

        $messages = DB::table('messages')->whereIn('owner_id', Organization::query()->select('owner_user_id'))
            ->selectRaw(
                'COUNT(*) AS total,
                 SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS last_30_days,
                 SUM(CASE WHEN sender_type = ? THEN 1 ELSE 0 END) AS received,
                 SUM(CASE WHEN sender_type IN (?, ?) AND status = ? THEN 1 ELSE 0 END) AS sent,
                 SUM(CASE WHEN sender_type IN (?, ?) AND status = ? THEN 1 ELSE 0 END) AS delivered,
                 SUM(CASE WHEN sender_type IN (?, ?) AND status = ? THEN 1 ELSE 0 END) AS read_count,
                 SUM(CASE WHEN sender_type IN (?, ?) AND status = ? THEN 1 ELSE 0 END) AS failed',
                [now()->subDays(30), 'customer', 'agent', 'bot', 'sent', 'agent', 'bot', 'delivered', 'agent', 'bot', 'read', 'agent', 'bot', 'failed'],
            )
            ->first();

        $workspaceOwners = Organization::query()->select('owner_user_id');
        $templates = DB::table('message_templates')->whereIn('owner_id', clone $workspaceOwners)
            ->selectRaw('UPPER(status) AS state, COUNT(*) AS total')->groupByRaw('UPPER(status)')->pluck('total', 'state');
        $broadcasts = DB::table('broadcasts')->whereIn('owner_id', clone $workspaceOwners)
            ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');

        $conversations = DB::table('conversations')->whereIn('owner_id', Organization::query()->select('owner_user_id'))
            ->selectRaw(
                'COUNT(*) AS total,
                 SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS open',
                ['open'],
            )
            ->first();

        $contacts = DB::table('contacts')->whereIn('owner_id', Organization::query()->select('owner_user_id'))->count();
        $roleCount = Schema::hasTable('roles') ? DB::table('roles')->count() : 0;
        $entitledOrgs = Schema::hasTable('organization_module_entitlements')
            ? DB::table('organization_module_entitlements')->distinct()->count('organization_id')
            : 0;

        return [
            'generated_at' => now()->toIso8601String(),
            'organizations' => [
                'total' => (int) ($organizations->total ?? 0),
                'active' => (int) ($organizations->active ?? 0),
                'suspended' => (int) ($organizations->suspended ?? 0),
                'archived' => (int) ($organizations->archived ?? 0),
            ],
            'users' => [
                'total' => (int) ($users->total ?? 0),
                'active' => (int) ($users->active ?? 0),
                'platform_admins' => (int) $platformAdmins,
            ],
            'whatsapp' => [
                'total' => (int) ($whatsapp->total ?? 0),
                'connected' => (int) ($whatsapp->connected ?? 0),
                'disconnected' => (int) ($whatsapp->total ?? 0) - (int) ($whatsapp->connected ?? 0),
                'errors' => (int) ($whatsapp->errors ?? 0),
            ],
            'messages' => [
                'total' => (int) ($messages->total ?? 0),
                'last_30_days' => (int) ($messages->last_30_days ?? 0),
                'received' => (int) ($messages->received ?? 0),
                'sent' => (int) ($messages->sent ?? 0),
                'delivered' => (int) ($messages->delivered ?? 0),
                'read' => (int) ($messages->read_count ?? 0),
                'failed' => (int) ($messages->failed ?? 0),
            ],
            'conversations' => [
                'total' => (int) ($conversations->total ?? 0),
                'open' => (int) ($conversations->open ?? 0),
            ],
            'contacts' => (int) $contacts,
            'roles' => $roleCount,
            'entitled_organizations' => (int) $entitledOrgs,
            'templates' => ['total' => $templates->sum(), 'approved' => (int) $templates->get('APPROVED', 0), 'pending' => (int) $templates->get('PENDING', 0)],
            'broadcasts' => [
                'active' => $broadcasts->only(['scheduled', 'queued', 'sending'])->sum(),
                'completed' => (int) $broadcasts->get('completed', 0),
                'failed' => (int) $broadcasts->get('failed', 0),
            ],
            'api_records' => DB::table('enquiry_api_logs')->whereIn('owner_id', clone $workspaceOwners)->count(),
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null,
        ];
    }

    public function widgets(int $days = 30): array
    {
        return [
            'trend' => $this->messageTrend($days),
            'organization_growth' => $this->organizationGrowth($days),
            'recent_organizations' => Organization::query()->with('ownerUser:id,name,email')->latest('id')->limit(5)->get(),
            'integration_errors' => $this->integrationErrors(5),
        ];
    }

    private function organizationGrowth(int $days): array
    {
        $start = now()->subDays($days - 1)->startOfDay();
        $counts = DB::table('organizations')->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) AS day, COUNT(*) AS total')->groupBy('day')->pluck('total', 'day');
        $daysWithCounts = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $start->copy()->addDays($i)->toDateString();
            $daysWithCounts[] = ['day' => $day, 'total' => (int) ($counts[$day] ?? 0)];
        }
        return $daysWithCounts;
    }

    public function messageTrend(int $days = 7): array
    {
        $days = max(1, min($days, 30));
        $start = now()->subDays($days - 1)->startOfDay();

        $rows = DB::table('messages')->whereIn('owner_id', Organization::query()->select('owner_user_id'))
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) AS day,
                SUM(CASE WHEN sender_type = ? THEN 1 ELSE 0 END) AS received,
                SUM(CASE WHEN sender_type IN (?, ?) AND status IN (?, ?, ?) THEN 1 ELSE 0 END) AS sent',
                ['customer', 'agent', 'bot', 'sent', 'delivered', 'read'])
            ->groupBy('day')
            ->orderBy('day')
            ->get()->keyBy('day');

        $trend = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $start->copy()->addDays($i)->toDateString();
            $trend[] = [
                'day' => $day,
                'received' => (int) ($rows[$day]->received ?? 0),
                'sent' => (int) ($rows[$day]->sent ?? 0),
            ];
        }

        return $trend;
    }

    public function integrationErrors(int $limit = 5): array
    {
        return DB::table('whatsapp_configs')
            ->join('organizations', 'organizations.owner_user_id', '=', 'whatsapp_configs.owner_id')
            ->leftJoin('users', 'users.id', '=', 'whatsapp_configs.owner_id')
            ->whereNotNull('whatsapp_configs.last_registration_error')
            ->select([
                'whatsapp_configs.id',
                'whatsapp_configs.owner_id',
                'whatsapp_configs.phone_number_id',
                'whatsapp_configs.status',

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
