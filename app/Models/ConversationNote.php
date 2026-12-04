<?php

// Ye kisi specific chat ka internal note hai. Team chat ke context ya follow-up details save karne ke liye isse use karti hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationNote extends Model
{
    use BelongsToAccount;

    protected $fillable = ['owner_id', 'conversation_id', 'user_id', 'body'];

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
            return $this->belongsTo(User::class)->inWorkspace(\App\Support\AccountContext::currentOwnerId());
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
