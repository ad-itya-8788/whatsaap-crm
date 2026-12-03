<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuickReply extends Model
{
    protected $fillable = ['user_id', 'title', 'body', 'is_global', 'kind', 'interactive_payload'];

    protected $casts = [
        'is_global' => 'boolean',
        'interactive_payload' => 'array',
    ];

    public function user(): BelongsTo
    {
        try {
            return $this->belongsTo(User::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
