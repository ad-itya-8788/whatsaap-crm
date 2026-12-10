<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class AutomationChanged implements ShouldBroadcastNow
{
    public function __construct(private int $owner) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel("automations.{$this->owner}"), new PrivateChannel('platform-automations')];
    }

    public function broadcastAs(): string
    {
        return 'automation.changed';
    }
}
