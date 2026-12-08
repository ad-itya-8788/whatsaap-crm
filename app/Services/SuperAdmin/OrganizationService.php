<?php

// Ye service Super Admin ke liye organizations aur unke CRM counts fetch karti hai.

namespace App\Services\SuperAdmin;

use App\Models\Organization;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OrganizationService
{
    private const CONNECTED_STATUSES = ['connected', 'active', 'verified', 'ok'];

    // Purane owner accounts ke liye sirf missing organization rows banata hai.
    public function syncRegistry(): void
    {
        try {
            $ownerRoleId = DB::table('roles')->where('slug', 'owner')->value('id');
            if (! $ownerRoleId) {
                return;
            }

            DB::table('users')
                ->where('users.role_id', $ownerRoleId)
                ->whereNull('users.owner_id')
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
                }, 'users.id', 'id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Filters laga kar Organizations page ke records aur counts fetch karta hai.
    public function paginate(array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $this->syncRegistry();
        $perPage = min(max($perPage, 10), 50);
        $paginator = Organization::query()
            ->with('ownerUser:id,name,email,is_active,last_seen_at')
            ->status($filters['status'] ?? null)
            ->when($filters['from'] ?? null, fn ($query, $date) => $query->where('created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, $date) => $query->where('created_at', '<', \Carbon\CarbonImmutable::parse($date)->addDay()))
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        $stats = $this->statsFor($paginator->getCollection()->pluck('owner_user_id')->all());
        $paginator->getCollection()->each(function (Organization $organization) use ($stats): void {
            $organization->setAttribute('stats', $stats[(int) $organization->owner_user_id] ?? $this->emptyStats());
        });

        return $paginator;
    }

    // Organization header ke liye naam, status aur WhatsApp connection deta hai.
    public function context(Organization $organization): array
    {
        return $organization->only(['id', 'name', 'status']) + [
            'whatsapp_connected' => DB::table('whatsapp_configs')->where('owner_id', $organization->owner_user_id)
                ->whereIn('status', self::CONNECTED_STATUSES)->exists(),
        ];
    }

    // Overview page ke liye owner, modules, message trend aur CRM counts fetch karta hai.
    public function overview(Organization $organization, int $days): array
    {
        $organization->loadMissing('ownerUser:id,name,email,is_active,last_seen_at,created_at');
        $ownerId = (int) $organization->owner_user_id;
        $stats = $this->statsFor([$ownerId])[$ownerId] ?? $this->emptyStats();

        $stats['active_users'] = DB::table('users')->where('is_active', true)
            ->where(fn ($query) => $query->where('id', $ownerId)->orWhere('owner_id', $ownerId))->count();
        $stats['templates'] = DB::table('message_templates')->where('owner_id', $ownerId)->count();
        $stats['broadcasts'] = DB::table('broadcasts')->where('owner_id', $ownerId)->count();
        $delivery = DB::table('messages')->where('owner_id', $ownerId)
            ->whereIn('status', ['delivered', 'read', 'failed'])->whereIn('sender_type', ['agent', 'bot'])
            ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        foreach (['delivered', 'read', 'failed'] as $status) {
            $stats[$status] = (int) $delivery->get($status, 0);
        }

        $trend = DB::table('messages')
            ->where('owner_id', $ownerId)
            ->where('created_at', '>=', now()->subDays($days - 1)->startOfDay())
            ->selectRaw('DATE(created_at) as day, COUNT(*) as count')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn ($row) => ['day' => (string) $row->day, 'count' => (int) $row->count])
            ->all();

        return [
            'owner' => $organization->ownerUser,
            'stats' => $stats,
            'trend' => $trend,
            'modules' => \App\Services\PermissionCatalog::definitionsForOrganization($organization->id)
                ->where('action_key', 'view')->pluck('module_key')->unique()->values(),
            'recent_messages' => DB::table('messages')->where('owner_id', $ownerId)->orderByDesc('id')
                ->limit(5)->get(['id', 'sender_type', 'status', 'created_at']),
        ];
    }

    // Diye gaye owners ke CRM counts database mein group karta hai.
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

    // Di gayi table ki rows owner ke hisaab se count karta hai.
    private function counts(string $table, array $ownerIds): Collection
    {
        return DB::table($table)
            ->whereIn('owner_id', $ownerIds)
            ->selectRaw('owner_id, COUNT(*) AS aggregate')
            ->groupBy('owner_id')
            ->pluck('aggregate', 'owner_id');
    }

    // Bina records wale workspace ke liye zero counts deta hai.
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
