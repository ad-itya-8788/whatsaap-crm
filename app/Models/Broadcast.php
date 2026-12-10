<?php

// Ye WhatsApp broadcast campaign ka record hai. Audience, template, schedule aur delivery counts manage karne ke kaam aata hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Broadcast extends Model
{
    use BelongsToAccount;
    use \Illuminate\Database\Eloquent\SoftDeletes;

    protected $fillable = [
        'owner_id',
        'user_id',
        'submission_id',
        'template_id',
        'name',
        'status',
        'scheduled_at',
        'audience',
        'personalization',
        'total',
        'sent',
        'delivered',
        'read',
        'replied',
        'failed',
        'started_at',
        'completed_at',
        'last_error',
    ];

    protected $hidden = ['submission_id'];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'audience' => 'array',
        'personalization' => 'array',
    ];

    public function creator(): BelongsTo
    {
        try {
            return $this->belongsTo(User::class, 'user_id')->inWorkspace(\App\Support\AccountContext::currentOwnerId());
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function template(): BelongsTo
    {
        try {
            return $this->belongsTo(MessageTemplate::class, 'template_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function recipients(): HasMany
    {
        try {
            return $this->hasMany(BroadcastRecipient::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
