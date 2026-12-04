<?php

// Ye team member ka role aur module permissions define karta hai. Isse pata chalta hai user app ke kaunse sections access kar sakta hai.

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    public const MODULES = [
        'dashboard' => ['label' => 'Dashboard', 'path' => '/dashboard'],
        'inbox' => ['label' => 'Inbox', 'path' => '/inbox'],
        'notifications' => ['label' => 'Notifications', 'path' => '/notifications'],
        'contacts' => ['label' => 'Contacts', 'path' => '/contacts'],
        'broadcasts' => ['label' => 'Broadcasts', 'path' => '/broadcasts'],
        'ai_agents' => ['label' => 'AI Agents', 'path' => '/agents'],
        'workspace' => ['label' => 'Tags & fields', 'path' => '/workspace'],
        'templates' => ['label' => 'Message Templates', 'path' => '/templates'],
        'reports' => ['label' => 'Reports', 'path' => '/reports'],
        'team' => ['label' => 'Team', 'path' => '/team'],
        'settings' => ['label' => 'Settings', 'path' => '/settings'],
    ];

    protected $fillable = ['owner_id', 'name', 'slug', 'module_access'];

    public function scopeVisibleTo(Builder $query, int $ownerId): Builder
    {
        try {
            return $query->where(fn (Builder $inner) => $inner->where('owner_id', $ownerId)
                ->orWhere(fn (Builder $shared) => $shared->whereNull('owner_id')->whereIn('slug', ['owner', 'agent', 'viewer'])));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function owner(): BelongsTo
    {
        try {
            return $this->belongsTo(User::class, 'owner_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    protected function casts(): array
    {
        try {
            return ['module_access' => 'array'];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function users(): HasMany
    {
        try {
            return $this->hasMany(User::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
