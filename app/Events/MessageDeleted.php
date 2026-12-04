<?php

// Ye file deleted message ka realtime update ke liye hai.

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class MessageDeleted implements ShouldBroadcastNow
{
    public function __construct(
        public int $ownerId,
        public int $conversationId,
        public int $message_id,
        public array $conversation,
        public array $recipients = [],
    ) {}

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
            return [
                'conversation_id' => $this->conversationId,
                'message_id' => $this->message_id,
                'conversation' => $this->conversation,
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function broadcastAs(): string
    {
        try {
            return 'message.deleted';
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
