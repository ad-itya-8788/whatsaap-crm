<?php

// Ye service platform organizations ko unke existing owner user/owner_id data ke saath read-only enrich karti hai.
// Sab aggregate queries explicit owner_id par filter karti hain, isliye cross-organization leakage nahi hoti.

namespace App\Services\SuperAdmin;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OrganizationService
{
    private const CONNECTED_STATUSES = ['connected', 'active', 'verified', 'ok'];

    public function __construct(private readonly AuditLogService $auditLogs)
    {
    }

    /**
     * Self-heal the platform registry from the existing owner users. Only the
     * registry row is created; no CRM data is touched and existing rows are
     * never overwritten.
     */
    public function syncRegistry(): void
    {
        try {
            $ownerRoleId = DB::table('roles')->where('slug', 'owner')->value('id');
            if (! $ownerRoleId) {
                return;
            }

            DB::table('users')
                ->where('users.role_id', $ownerRoleId)
                ->whereNotExists(fn ($query) => $query
                    ->select(DB::raw(1))
                    ->from('organizations')
                    ->whereColumn('organizations.owner_user_id', 'users.id'))
                ->select(['users.id', 'users.name', 'users.email'])
                ->orderBy('users.id')
                ->chunkById(200, function ($users): void {
                    $now = now();
                    $rows = [];
                    foreach ($users as $user) {
                        $rows[] = [
                            'owner_user_id' => $user->id,
                            'name' => trim((string) ($user->name ?: $user->email ?: 'Organization '.$user->id)),
                            'status' => Organization::STATUS_ACTIVE,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }

                    if ($rows !== []) {
                        DB::table('organizations')->insertOrIgnore($rows);
                    }
                }, 'users.id', 'users.id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function paginate(array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $this->syncRegistry();
        $perPage = min(max($perPage, 10), 50);
        $paginator = Organization::query()
            ->with('ownerUser:id,name,email,is_active,last_seen_at')
            ->search($filters['search'] ?? null)
            ->status($filters['status'] ?? null)
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        $stats = $this->statsFor($paginator->getCollection()->pluck('owner_user_id')->all());
        $paginator->getCollection()->each(function (Organization $organization) use ($stats): void {
            $organization->setAttribute('stats', $stats[(int) $organization->owner_user_id] ?? $this->emptyStats());
        });

        return $paginator;
    }

    public function show(Organization $organization): array
    {
        $organization->loadMissing('ownerUser:id,name,email,is_active,last_seen_at,created_at');
        $ownerId = (int) $organization->owner_user_id;
        $stats = $this->statsFor([$ownerId])[$ownerId] ?? $this->emptyStats();

        $users = User::query()
            ->with('assignedRole:id,name,slug,module_access')
            ->where(fn ($query) => $query->whereKey($ownerId)->orWhere('owner_id', $ownerId))
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_active' => (bool) $user->is_active,
                'is_owner' => $user->isOwner(),
                'role' => $user->isOwner() ? 'owner' : $user->assignedRole?->slug,
                'role_name' => $user->assignedRole?->name ?? ($user->isOwner() ? 'Owner' : null),
                'module_access' => $user->allowedModules(),
                'last_seen_at' => $user->last_seen_at,
                'created_at' => $user->created_at,
            ]);

        $whatsapp = DB::table('whatsapp_configs')
            ->where('owner_id', $ownerId)
            ->select([
                'id', 'owner_id', 'phone_number_id', 'waba_id', 'status',
                'connected_at', 'registered_at', 'subscribed_apps_at',
                'last_registration_error', 'created_at', 'updated_at',
            ])
            ->orderByDesc('id')
            ->get();

        $trend = DB::table('messages')
            ->where('owner_id', $ownerId)
            ->where('created_at', '>=', now()->subDays(13)->startOfDay())
            ->selectRaw('DATE(created_at) as day, COUNT(*) as count')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn ($row) => ['day' => (string) $row->day, 'count' => (int) $row->count])
            ->all();

        return [
            'organization' => $organization,
            'owner' => $organization->ownerUser,
            'stats' => $stats,
            'users' => $users,
            'whatsapp' => $whatsapp,
            'quota' => [
                'limit' => $organization->message_quota,
                'used' => $stats['messages'],
                'remaining' => $organization->message_quota === null
                    ? null
                    : max(0, (int) $organization->message_quota - (int) $stats['messages']),
                'percent' => $organization->message_quota
                    ? min(100, round(($stats['messages'] / max(1, (int) $organization->message_quota)) * 100, 1))
                    : null,
            ],
            'trend' => $trend,
            'recent_activity' => $this->auditLogs->forOrganization($organization->id, 12),
        ];
    }

    public function options(): Collection
    {
        return Organization::query()
            ->orderBy('name')
            ->get(['id', 'name', 'status', 'owner_user_id']);
    }

    public function statsFor(array $ownerIds): array
    {
        $ownerIds = array_values(array_filter(array_map('intval', $ownerIds)));
        if ($ownerIds === []) {
            return [];
        }

        $userCounts = DB::table('users')
            ->selectRaw('CASE WHEN owner_id IS NULL THEN id ELSE owner_id END AS tenant_id, COUNT(*) AS aggregate')
            ->where(fn ($query) => $query->whereIn('id', $ownerIds)->orWhereIn('owner_id', $ownerIds))
            ->groupBy('tenant_id')
            ->pluck('aggregate', 'tenant_id');

        $messageCounts = $this->counts('messages', $ownerIds);
        $lastMessages = DB::table('messages')
            ->whereIn('owner_id', $ownerIds)
            ->selectRaw('owner_id, MAX(created_at) AS last_message_at')
            ->groupBy('owner_id')
            ->pluck('last_message_at', 'owner_id');
        $conversationCounts = $this->counts('conversations', $ownerIds);
        $openConversations = DB::table('conversations')
            ->whereIn('owner_id', $ownerIds)
            ->where('status', 'open')
            ->selectRaw('owner_id, COUNT(*) AS aggregate')
            ->groupBy('owner_id')
            ->pluck('aggregate', 'owner_id');
        $contactCounts = $this->counts('contacts', $ownerIds);

        $whatsapp = DB::table('whatsapp_configs')
            ->whereIn('owner_id', $ownerIds)
            ->selectRaw(
                'owner_id, COUNT(*) AS total,
                 SUM(CASE WHEN LOWER(status) IN (?, ?, ?, ?) THEN 1 ELSE 0 END) AS connected,
                 SUM(CASE WHEN last_registration_error IS NOT NULL THEN 1 ELSE 0 END) AS errors',
                self::CONNECTED_STATUSES,
            )
            ->groupBy('owner_id')
            ->get()
            ->keyBy('owner_id');

        $stats = [];
        foreach ($ownerIds as $ownerId) {
            $wa = $whatsapp->get($ownerId);
            $stats[$ownerId] = [
                'users' => (int) ($userCounts[$ownerId] ?? 0),
                'messages' => (int) ($messageCounts[$ownerId] ?? 0),
                'conversations' => (int) ($conversationCounts[$ownerId] ?? 0),
                'open_conversations' => (int) ($openConversations[$ownerId] ?? 0),
                'contacts' => (int) ($contactCounts[$ownerId] ?? 0),
                'whatsapp_accounts' => (int) ($wa->total ?? 0),
                'whatsapp_connected' => (int) ($wa->connected ?? 0),
                'integration_errors' => (int) ($wa->errors ?? 0),
                'last_message_at' => $lastMessages[$ownerId] ?? null,
            ];
        }

        return $stats;
    }

    private function counts(string $table, array $ownerIds): Collection
    {
        return DB::table($table)
            ->whereIn('owner_id', $ownerIds)
            ->selectRaw('owner_id, COUNT(*) AS aggregate')
            ->groupBy('owner_id')
            ->pluck('aggregate', 'owner_id');
    }

    private function emptyStats(): array
    {
        return [
            'users' => 0,
            'messages' => 0,
            'conversations' => 0,
            'open_conversations' => 0,
            'contacts' => 0,
            'whatsapp_accounts' => 0,
            'whatsapp_connected' => 0,
            'integration_errors' => 0,
            'last_message_at' => null,
        ];
    }
}
