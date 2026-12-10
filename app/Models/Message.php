<?php

// Ye chat ke ek incoming ya outgoing message ka record hai. Content, attachments, reply, reactions aur delivery status save karta hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Message extends Model
{
    use BelongsToAccount;

    protected static function booted(): void
    {
        static::created(function (Message $message): void {
            $template = $message->sender_type !== 'customer' && $message->content_type === 'template';
            // A normal conversation can never move back to the template-only list.
            $conversation = Conversation::forOwner((int) $message->owner_id)->whereKey($message->conversation_id);
            if ($template) {
                $conversation->where('inbox_kind', Conversation::INBOX_EMPTY)->update(['inbox_kind' => Conversation::INBOX_TEMPLATE]);
            } else {
                $conversation->whereIn('inbox_kind', [Conversation::INBOX_EMPTY, Conversation::INBOX_TEMPLATE])->update([
                    'inbox_kind' => Conversation::INBOX_NORMAL,
                    'inbox_promoted_at' => now(),
                ]);
            }
        });
    }

    protected $hidden = ['idempotency_hash', 'queue_retry_data', 'queue_connection_id', 'queue_attempts', 'queue_processed_at'];

    protected $fillable = [
        'owner_id', 'conversation_id', 'sender_type', 'sender_id', 'content_type', 'content_text', 'media_url', 'media_type',
        'filename', 'template_name', 'message_template_id', 'message_id', 'status', 'reply_to_message_id', 'interactive_reply_id',
        'interactive_payload', 'error_code', 'error_title', 'error_details', 'provider_timestamp', 'meta',
        'idempotency_key', 'idempotency_hash', 'ai_generated',
    ];

    protected $casts = [
        'interactive_payload' => 'array',
        'meta' => 'array',
        'provider_timestamp' => 'datetime',
        'ai_generated' => 'boolean',
        'queue_retry_data' => 'encrypted:array',
        'queue_processed_at' => 'datetime',
    ];

    public function conversation(): BelongsTo
    {
        try {
            return $this->belongsTo(Conversation::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function reactions(): HasMany
    {
        try {
            return $this->hasMany(MessageReaction::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function replyTo(): BelongsTo
    {
        try {
            return $this->belongsTo(self::class, 'reply_to_message_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function template(): BelongsTo
    {
        try {
            $relation = $this->belongsTo(MessageTemplate::class, 'message_template_id');
            if ($this->owner_id !== null) {
                $relation->where('message_templates.owner_id', $this->owner_id);
            }

            return $relation;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
