<?php

// Ye file message delivery aur read status ka realtime update ke liye hai.

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class MessageStatusChanged implements ShouldBroadcastNow
{
    public function __construct(
        public int $ownerId,
        public int $conversationId,
        public array $message,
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
            return ['message' => $this->message];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function broadcastAs(): string
    {
        try {
            return 'message.status';
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
