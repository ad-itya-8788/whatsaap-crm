<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class MessageQueueChanged implements ShouldBroadcastNow
{
    public function __construct(private int $owner, private ?array $recipient = null) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel("message-queue.{$this->owner}"), new PrivateChannel('platform-message-queue')];
    }

    public function broadcastAs(): string
    {
        return 'queue.changed';
    }

    public function broadcastWith(): array
    {
        return $this->recipient ?? [];
    }
}
