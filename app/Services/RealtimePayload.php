<?php

// Ye file realtime events aur sync responses ka data format karna ke liye hai.

namespace App\Services;

use App\Models\Conversation;
use App\Models\Message;

class RealtimePayload
{
    public function message(Message $message): array
    {
        try {
            $message->loadMissing([
                'replyTo:id,content_text,sender_type,content_type,filename',
                'template:id,owner_id,name,language,body_text',
                'reactions:id,message_id,actor_type,actor_id,emoji,created_at',
            ]);
            if ($message->template && (int) $message->template->owner_id !== (int) $message->owner_id) {
                $message->setRelation('template', null);
            }
            $message->reactions->each(fn ($reaction) => $reaction->setAttribute('conversation_id', $message->conversation_id));

            return $message->toArray();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function conversation(Conversation $conversation): array
    {
        try {
            $conversation->loadMissing(['contact.tags', 'assignedAgent:id,name,avatar_url']);
            if (! array_key_exists('notes_count', $conversation->getAttributes())) {
                $conversation->loadCount('notes');
            }

            return $conversation->toArray();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
