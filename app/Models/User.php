<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $attributes = ['is_active' => true];

    protected $fillable = [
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

    public function assignedRole(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        try {
            return $this->belongsTo(Role::class, 'role_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function isOwner(): bool
    {
        try {
            // Before the role migration, only an existing exact Owner assignment is trusted.
            if (! array_key_exists('role_id', $this->getAttributes())) {
                return $this->getRawOriginal('role') === 'owner';
            }

            return $this->assignedRole?->slug === 'owner';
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
