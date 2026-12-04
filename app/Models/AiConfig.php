<?php

// Ye workspace ki AI settings ka record hai. AI provider, model aur auto-reply rules set karne ke kaam aata hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiConfig extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'owner_id',
        'updated_by',
        'provider',
        'model',
        'base_url',
        'api_key',
        'embeddings_api_key',
        'system_prompt',
        'is_active',
        'auto_reply_enabled',
        'auto_reply_max_per_conversation',
        'handoff_agent_id',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'auto_reply_enabled' => 'boolean',
        'auto_reply_max_per_conversation' => 'integer',
    ];

    protected $hidden = ['api_key', 'embeddings_api_key'];

    public function editor(): BelongsTo
    {
        try {
            return $this->belongsTo(User::class, 'updated_by')->inWorkspace(\App\Support\AccountContext::currentOwnerId());
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
