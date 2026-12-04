<?php

namespace Tests\Unit;

use App\Events\ConversationDeleted;
use App\Events\MessageCreated;
use App\Events\MessageDeleted;
use App\Events\MessageStatusChanged;
use App\Events\MessageUpdated;
use App\Events\NotificationCreated;
use PHPUnit\Framework\TestCase;

class RealtimeEventPayloadTest extends TestCase
{
    public function test_message_created_broadcast_contains_message_and_conversation(): void
    {
        $message = ['id' => 17, 'conversation_id' => 4];
        $conversation = ['id' => 4, 'last_message_text' => 'Hello'];

        $event = new MessageCreated(1, 4, $message, $conversation, [2]);

        $this->assertSame(['message' => $message, 'conversation' => $conversation], $event->broadcastWith());
    }

    public function test_message_update_and_status_broadcast_the_message(): void
    {
        $message = ['id' => 17, 'status' => 'delivered'];

        $this->assertSame(['message' => $message], (new MessageUpdated(1, 4, $message, [2]))->broadcastWith());
        $this->assertSame(['message' => $message], (new MessageStatusChanged(1, 4, $message, [2]))->broadcastWith());
    }

    public function test_message_and_conversation_deletion_broadcast_identifiers(): void
    {
        $conversation = ['id' => 4, 'unread_count' => 0];

        $this->assertSame([
            'conversation_id' => 4,
            'message_id' => 17,
            'conversation' => $conversation,
        ], (new MessageDeleted(1, 4, 17, $conversation, [2]))->broadcastWith());
        $this->assertSame(['conversation_id' => 4], (new ConversationDeleted(1, 4, [2]))->broadcastWith());
    }

    public function test_notification_broadcast_contains_notification_payload(): void
    {
        $notification = ['id' => 8, 'type' => 'message'];

        $this->assertSame(
            ['notification' => $notification],
            (new NotificationCreated(1, 2, $notification))->broadcastWith(),
        );
    }
}
