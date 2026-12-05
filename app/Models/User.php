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

    public function allowedModules(): array
    {
        try {
            if (! $this->is_active) {
                return [];
            }

            if ($this->isSuperAdmin()) {
                return array_keys(Role::MODULES);
            }

            if ($this->isOwner()) {
                // Owner access is still bounded by Super Admin org entitlements when configured.
                $organizationId = $this->organizationIdForOwner();
                if ($organizationId && PermissionCatalog::ready()) {
                    $entitled = PermissionCatalog::definitions()
                        ->filter(fn ($p) => $p->action_key === 'view')
                        ->pluck('module_key', 'id');
                    $entitledIds = \App\Models\OrganizationModuleEntitlement::query()
                        ->where('organization_id', $organizationId)
                        ->pluck('permission_definition_id');
                    if ($entitledIds->isNotEmpty()) {
                        return PermissionCatalog::definitions()
                            ->whereIn('id', $entitledIds)
                            ->where('action_key', 'view')
                            ->pluck('module_key')->unique()->values()->all();
                    }
                }

                return array_keys(Role::MODULES);
            }

            $role = $this->assignedRole;
            if (! $role) {
                return [];
            }

            $organizationId = $this->organizationIdForMember();
            return PermissionCatalog::effectiveModulesForRole($role, $organizationId);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function hasModuleAccess(string $module): bool
    {
        return $this->hasPermission($module, 'view');
    }

    public function hasPermission(string $module, string $action = 'view'): bool
    {
        try {
            if (! $this->is_active) {
                return false;
            }

            if ($this->isSuperAdmin()) {
                return true;
            }

            if ($this->isOwner()) {
                $organizationId = $this->organizationIdForOwner();
                if ($organizationId && PermissionCatalog::ready()) {
                    $permission = PermissionCatalog::definitions()->first(fn ($p) => $p->module_key === $module && $p->action_key === $action);
                    if ($permission) {
                        $hasEntitlement = \App\Models\OrganizationModuleEntitlement::query()
                            ->where('organization_id', $organizationId)
                            ->where('permission_definition_id', $permission->id)
                            ->exists();
                        // If entitlements were configured for org, owner is bounded by them.
                        $orgHasAny = \App\Models\OrganizationModuleEntitlement::query()->where('organization_id', $organizationId)->exists();
                        if ($orgHasAny) {
                            return $hasEntitlement;
                        }
                    }
                }
                return array_key_exists($module, Role::MODULES);
            }

            $role = $this->assignedRole;
            if (! $role || $role->is_active === false) {
                return false;
            }

            $organizationId = $this->organizationIdForMember();
            return PermissionCatalog::roleHasPermission($role, $organizationId, $module, $action);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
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
