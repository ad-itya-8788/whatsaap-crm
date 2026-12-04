<?php

// Ye file naye CRM notification ka realtime update ke liye hai.

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class NotificationCreated implements ShouldBroadcastNow
{
    public function __construct(public int $ownerId, public int $userId, public array $notification) {}

    public function broadcastOn(): array
    {
        try {
            return [new PrivateChannel("inbox-activity.{$this->ownerId}.{$this->userId}")];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function broadcastWith(): array
    {
        try {
            return ['notification' => $this->notification];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function broadcastAs(): string
    {
        try {
            return 'notification.created';
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
