<?php

// Ye file deleted chat ka realtime update ke liye hai.

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class ConversationDeleted implements ShouldBroadcastNow
{
    public function __construct(public int $ownerId, public int $conversationId, public array $recipients = []) {}

    public function broadcastOn(): array
    {
        try {
            return array_map(fn ($id) => new PrivateChannel("inbox-activity.{$this->ownerId}.{$id}"), $this->recipients);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function broadcastWith(): array
    {
        try {
            return ['conversation_id' => $this->conversationId];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function broadcastAs(): string
    {
        try {
            return 'conversation.deleted';
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
