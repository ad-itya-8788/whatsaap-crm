<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationNote extends Model
{
    protected $fillable = ['conversation_id', 'user_id', 'body'];

    public function conversation(): BelongsTo
    {
        try {
            return $this->belongsTo(Conversation::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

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
