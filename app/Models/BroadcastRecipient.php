<?php

// Ye broadcast mein ek contact ka record hai. Uska message, template variables aur delivery status track karta hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BroadcastRecipient extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'owner_id',
        'broadcast_id',
        'contact_id',
        'message_id',
        'attempt_version',
        'variables',
        'status',
        'error',
        'provider_error',
        'sent_at',
        'attempt_count',
        'processing_at',
    ];

    protected $casts = [
        'variables' => 'array',
        'provider_error' => 'array',
        'sent_at' => 'datetime',
        'processing_at' => 'datetime',
    ];

    public function broadcast(): BelongsTo
    {
        try {
            return $this->belongsTo(Broadcast::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function contact(): BelongsTo
    {
        try {
            return $this->belongsTo(Contact::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function message(): BelongsTo
    {
        try {
            return $this->belongsTo(Message::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
