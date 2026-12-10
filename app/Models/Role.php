<?php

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
        'automations' => ['label' => 'Automations', 'path' => '/automations'],
        'message_queue' => ['label' => 'Message Queue', 'path' => '/message-queue'],
        'broadcasts' => ['label' => 'Broadcasts', 'path' => '/broadcasts'],
        'ai_agents' => ['label' => 'AI Agents', 'path' => '/agents'],
        'workspace' => ['label' => 'Tags & fields', 'path' => '/workspace'],
        'templates' => ['label' => 'Message Templates', 'path' => '/templates'],
        'reports' => ['label' => 'Reports', 'path' => '/reports'],
        'team' => ['label' => 'Team', 'path' => '/team'],
        'settings' => ['label' => 'Settings', 'path' => '/settings'],
    ];

    protected $fillable = ['owner_id', 'name', 'slug', 'description', 'module_access', 'is_active', 'is_system'];

    protected function casts(): array
    {
        try {
            return [
                'module_access' => 'array',
                'is_active' => 'boolean',
                'is_system' => 'boolean',
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function scopeVisibleTo(Builder $query, int $ownerId): Builder
    {
        try {
            // Global roles are available to every organization; custom owner roles remain visible to that owner.
            return $query->where(fn (Builder $inner) => $inner->where('owner_id', $ownerId)
                ->orWhereNull('owner_id'))
                ->where(function (Builder $inner) {
                    $inner->where('is_active', true)->orWhereNull('is_active');
                });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function scopeGlobal(Builder $query): Builder
    {
        return $query->whereNull('owner_id');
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
