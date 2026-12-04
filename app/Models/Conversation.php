<?php

// Ye Inbox ki ek chat ka record hai. Contact, assigned agent, unread count, status aur message history ko jodta hai.

namespace App\Models;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Conversation extends Model {
    use BelongsToAccount;
    protected $fillable = [
        'owner_id','user_id','contact_id','status','assigned_agent_id','last_message_text','last_message_at',
        'unread_count','last_inbound_at','last_reply_at','closed_at','first_inbound_at',
        'ai_autoreply_disabled','ai_reply_count','ai_handoff_summary'
    ];
    protected $casts = [
        'last_message_at'=>'datetime','last_inbound_at'=>'datetime','last_reply_at'=>'datetime',
        'closed_at'=>'datetime','first_inbound_at'=>'datetime',
        'ai_autoreply_disabled'=>'boolean','ai_reply_count'=>'integer'
    ];

    public function contact(): BelongsTo
    {
        try {
            return $this->belongsTo(Contact::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function messages(): HasMany
    {
        try {
            return $this->hasMany(Message::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function notes(): HasMany
    {
        try {
            return $this->hasMany(ConversationNote::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function assignedAgent(): BelongsTo
    {
        try {
            return $this->belongsTo(User::class, 'assigned_agent_id')->inWorkspace(\App\Support\AccountContext::currentOwnerId());
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
