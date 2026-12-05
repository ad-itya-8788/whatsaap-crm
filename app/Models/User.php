<?php

// Ye workspace owner ya team member ka account hai. Login, profile, role aur workspace access ke liye use hota hai.

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $attributes = ['is_active' => true];

    protected $fillable = [
        'owner_id',
        'name',
        'email',
        'password',
        'role_id',
        'avatar_url',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        try {
            return [
                'email_verified_at' => 'datetime',
                'password' => 'hashed',
                'is_active' => 'boolean',
                'last_seen_at' => 'datetime',
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function getAvatarUrlAttribute(?string $path): ?string
    {
        return $path ? '/api/app/member-avatars/'.$this->id : null;
    }

    public function scopeInWorkspace(\Illuminate\Database\Eloquent\Builder $query, ?int $ownerId): \Illuminate\Database\Eloquent\Builder
    {
        if ($ownerId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(fn ($members) => $members->whereKey($ownerId)
            ->orWhere(fn ($team) => $team->where('users.owner_id', $ownerId)
                ->whereHas('assignedRole', fn ($role) => $role->where('slug', '!=', 'owner')->visibleTo($ownerId))));
    }

    public function assignedRole(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        try {
            return $this->belongsTo(Role::class, 'role_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function owner(): BelongsTo
    {
        try {
            return $this->belongsTo(self::class, 'owner_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function teamMembers(): HasMany
    {
        try {
            return $this->hasMany(self::class, 'owner_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function accountOwnerId(): ?int
    {
        try {
            return $this->isOwner() ? (int) $this->id : ($this->owner_id ? (int) $this->owner_id : null);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function isOwner(): bool
    {
        try {
            return $this->assignedRole?->slug === 'owner';
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function isSuperAdmin(): bool
    {
        try {
            return $this->assignedRole?->slug === 'super_admin';
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function allowedModules(): array
    {
        try {
            if (! $this->is_active) {
                return [];
            }

            if ($this->isSuperAdmin()) {
                return array_keys(Role::MODULES);
            }

            return $this->isOwner() ? array_keys(Role::MODULES) : ($this->assignedRole?->module_access ?? []);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function hasModuleAccess(string $module): bool
    {
        try {
            return $this->is_active && ($this->isOwner() || in_array($module, $this->allowedModules(), true));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
