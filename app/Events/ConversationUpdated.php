<?php

// Ye file chat changes ka realtime update ke liye hai.

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class ConversationUpdated implements ShouldBroadcastNow
{
    public function __construct(public int $ownerId, public array $conversation, public array $recipients = []) {}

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
            return ['conversation' => $this->conversation];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function broadcastAs(): string
    {
        try {
            return 'conversation.updated';
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
