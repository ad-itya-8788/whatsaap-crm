<?php

// Ye workspace ki external API key ka record hai. Key hash, scopes aur expiry se API access check hota hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ApiKey extends Model
{
    use BelongsToAccount;

    public const SCOPES = [
        'messages:send', 'messages:read', 'contacts:read', 'contacts:write',
        'conversations:read', 'broadcasts:send', 'webhooks:manage', 'enquiries:send',
        'template-mappings:read', 'templates:read',
    ];

    protected $fillable = ['owner_id', 'created_by', 'name', 'key_prefix', 'key_hash', 'scopes', 'expires_at', 'is_active'];

    protected $hidden = ['key_hash'];

    protected $casts = [
        'scopes' => 'array',
        'is_active' => 'boolean',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function isUsable(): bool
    {
        try {
            return $this->is_active && ! $this->revoked_at && ! $this->expires_at?->isPast();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function mappings(): HasMany
    {
        try {
            return $this->hasMany(EnquiryTemplateMapping::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function enquiryLogs(): HasMany
    {
        try {
            return $this->hasMany(EnquiryApiLog::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
