<?php

// Ye contact par likha gaya internal note hai. Team isse contact ke baare mein context save karti hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactNote extends Model
{
    use BelongsToAccount;

    protected $fillable = ['owner_id', 'user_id', 'body'];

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
