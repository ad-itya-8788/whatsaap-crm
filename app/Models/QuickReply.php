<?php

// Ye Inbox mein reuse karne ke liye saved reply hai. Agent ise chat composer se jaldi insert kar sakta hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuickReply extends Model
{
    use BelongsToAccount;

    protected $fillable = ['owner_id', 'user_id', 'title', 'body', 'is_global', 'kind', 'interactive_payload'];

    protected $casts = [
        'is_global' => 'boolean',
        'interactive_payload' => 'array',
    ];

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
