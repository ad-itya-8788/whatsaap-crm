<?php

// Ye platform organization registry ka model hai. Har organization maujooda owner user se 1:1 mapped hai.
// CRM data ownership users.owner_id aur har owned table ke owner_id se hi resolve hoti hai.

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organization extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    protected $fillable = [
        'owner_user_id',
        'name',
        'status',
        'suspended_at',
        'suspended_reason',
        'message_quota',
    ];

    protected $casts = [
        'suspended_at' => 'datetime',
        'message_quota' => 'integer',
    ];

    public function ownerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($term): void {
            $inner->where('name', 'like', "%{$term}%")
                ->orWhereHas('ownerUser', fn (Builder $owner) => $owner
                    ->where('name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%"));
        });
    }

    public function scopeStatus(Builder $query, ?string $status): Builder
    {
        $status = strtolower(trim((string) $status));

        return in_array($status, [self::STATUS_ACTIVE, self::STATUS_SUSPENDED], true)
            ? $query->where('status', $status)
            : $query;
    }
}
