<?php

namespace App\Models;

use App\Services\PermissionCatalog;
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

    private ?array $effectivePermissionActions = null;

    public function permissionActions(): array
    {
        if (! $this->is_active) {
            return [];
        }

        return $this->effectivePermissionActions ??= $this->resolvePermissionActions();
    }

    private function resolvePermissionActions(): array
    {
        if ($this->isSuperAdmin()) {
            return PermissionCatalog::MODULE_ACTIONS;
        }

        if ($this->isOwner()) {
            $organizationId = $this->organizationIdForOwner();
            if ($organizationId && PermissionCatalog::ready()) {
                $ids = PermissionCatalog::organizationEntitledPermissionIds($organizationId)->flip();
                if ($ids->isNotEmpty()) {
                    return PermissionCatalog::definitions()->filter(fn ($permission) => $ids->has($permission->id))
                        ->groupBy('module_key')->map(fn ($permissions) => $permissions->pluck('action_key')->all())
                        ->filter(fn ($actions) => in_array('view', $actions, true))->all();
                }
            }

            return PermissionCatalog::MODULE_ACTIONS;
        }

        return $this->assignedRole
            ? PermissionCatalog::actionsForRole($this->assignedRole, $this->organizationIdForMember())
            : [];
    }

    public function requiresSignupVerification(): bool
    {
        return $this->signup_terms_accepted_at !== null && ! $this->hasVerifiedEmail();
    }

    public function allowedModules(): array
    {
        return array_keys($this->permissionActions());
    }

    public function hasModuleAccess(string $module): bool
    {
        return $this->hasPermission($module, 'view');
    }

    public function hasPermission(string $module, string $action = 'view'): bool
    {
        return in_array($action, $this->permissionActions()[$module] ?? [], true);
    }

    public function canViewWorkspaceInbox(): bool
    {
        return $this->isOwner() || ($this->permissionActions()['inbox'] ?? []) === ['view'];
    }

    public function organizationIdForOwner(): ?int
    {
        if (! $this->isOwner()) {
            return null;
        }

        if (! \Illuminate\Support\Facades\Schema::hasTable('organizations')) {
            return null;
        }

        return \App\Models\Organization::query()->where('owner_user_id', $this->id)->value('id');
    }

    public function organizationIdForMember(): ?int
    {
        $ownerId = $this->accountOwnerId();
        if (! $ownerId || ! \Illuminate\Support\Facades\Schema::hasTable('organizations')) {
            return null;
        }

        return \App\Models\Organization::query()->where('owner_user_id', $ownerId)->value('id');
    }
}
