<?php

// Ye service Super Admin audit trail likhne aur filter/paginate karne ke liye hai.
// Secrets (password/token/api key) kabhi audit metadata mein store nahi hote.

namespace App\Services\SuperAdmin;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class AuditLogService
{
    private const SECRET_KEY_PATTERN = '/(password|passwd|secret|token|api[_-]?key|authorization|credential)/i';

    public function record(User $actor, string $action, array $context = []): AuditLog
    {
        return AuditLog::create([
            'actor_user_id' => $actor->id,
            'organization_id' => $context['organization_id'] ?? null,
            'action' => $action,
            'target_type' => $context['target_type'] ?? null,
            'target_id' => $context['target_id'] ?? null,
            'reason' => $context['reason'] ?? null,
            'metadata' => $this->sanitize($context['metadata'] ?? null),
            'ip_address' => $context['ip_address'] ?? null,
        ]);
    }

    public function paginate(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $perPage = min(max($perPage, 10), 100);
        $search = trim((string) ($filters['search'] ?? ''));

        return AuditLog::query()
            ->with([
                'actor:id,name,email',
                'organization:id,name,owner_user_id',
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($inner) use ($search): void {
                    $inner->where('action', 'like', "%{$search}%")
                        ->orWhere('target_type', 'like', "%{$search}%")
                        ->orWhere('reason', 'like', "%{$search}%")
                        ->orWhereHas('actor', fn ($actor) => $actor
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%"))
                        ->orWhereHas('organization', fn ($org) => $org->where('name', 'like', "%{$search}%"));
                });
            })
            ->when(trim((string) ($filters['action'] ?? '')) !== '', fn ($query) => $query
                ->where('action', $filters['action']))
            ->when(filter_var($filters['organization_id'] ?? null, FILTER_VALIDATE_INT), fn ($query, $orgId) => $query
                ->where('organization_id', (int) $orgId))
            ->when(trim((string) ($filters['from'] ?? '')) !== '', fn ($query) => $query
                ->whereDate('created_at', '>=', $filters['from']))
            ->when(trim((string) ($filters['to'] ?? '')) !== '', fn ($query) => $query
                ->whereDate('created_at', '<=', $filters['to']))
            ->latest('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function recent(int $limit = 8): Collection
    {
        return AuditLog::query()
            ->with([
                'actor:id,name,email',
                'organization:id,name',
            ])
            ->latest('id')
            ->limit(max(1, min($limit, 50)))
            ->get();
    }

    public function forOrganization(int $organizationId, int $limit = 10): Collection
    {
        return AuditLog::query()
            ->with('actor:id,name,email')
            ->where('organization_id', $organizationId)
            ->latest('id')
            ->limit(max(1, min($limit, 50)))
            ->get();
    }

    public function actions(): array
    {
        return AuditLog::query()
            ->select('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action')
            ->all();
    }

    private function sanitize(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $clean = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match(self::SECRET_KEY_PATTERN, $key) === 1) {
                continue;
            }

            $clean[$key] = is_array($item) ? $this->sanitize($item) : $item;
        }

        return $clean;
    }
}
