<?php

// Ye kisi message par diya gaya emoji reaction hai. Isse pata chalta hai kisne message par react kiya.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessageReaction extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'owner_id', 'message_id', 'actor_type', 'actor_id', 'emoji',
    ];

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
