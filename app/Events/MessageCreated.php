<?php

// Ye file naye message ka realtime update ke liye hai.

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class MessageCreated implements ShouldBroadcastNow
{
    public function __construct(
        public int $ownerId,
        public int $conversationId,
        public array $message,
        public array $conversation,
        public array $recipients = [],
        public ?float $webhookReceivedAt = null,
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
                'message' => $this->message,
                'conversation' => $this->conversation,
                ...($this->webhookReceivedAt === null ? [] : ['webhook_received_at' => $this->webhookReceivedAt]),
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function broadcastAs(): string
    {
        try {
            return 'message.created';
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
