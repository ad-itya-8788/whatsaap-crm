<?php

// Delivery status tests: provider statuses advance monotonically, never
// downgrade a read message, and record per-status timestamps in meta for the UI.

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PendingMessageStatus;
use App\Models\Role;
use App\Models\User;
use App\Services\MessageStatusService;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessageStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private MessageStatusService $statuses;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate(
            ['owner_id' => null, 'slug' => 'owner'],
            ['name' => 'Owner', 'module_access' => array_keys(Role::MODULES)],
        );
        $this->owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => 'password',
            'role_id' => $role->id,
            'is_active' => true,
        ]);

        $this->statuses = app(MessageStatusService::class);
    }

    // The account global scope reads AccountContext, so service calls must run
    // inside the owner context just like real requests/jobs do.
    private function withOwner(callable $callback): mixed
    {
        return AccountContext::runFor($this->owner->id, $callback);
    }

    private function createOutgoing(string $wamid, string $senderType = 'agent'): Message
    {
        return $this->withOwner(function () use ($wamid, $senderType) {
            $contact = Contact::create([
                'owner_id' => $this->owner->id,
                'phone' => '919800000000',
                'phone_normalized' => '919800000000',
                'wa_user_id' => '919800000000',
                'name' => 'Test Customer',
            ]);
            $conversation = Conversation::create([
                'owner_id' => $this->owner->id,
                'contact_id' => $contact->id,
                'status' => 'open',
            ]);

            return Message::create([
                'owner_id' => $this->owner->id,
                'conversation_id' => $conversation->id,
                'sender_type' => $senderType,
                'content_type' => 'text',
                'content_text' => 'outgoing',
                'message_id' => $wamid,
                'status' => $senderType === 'customer' ? 'received' : 'sent',
                'meta' => ['phone_number_id' => '222222'],
            ]);
        });
    }

    private function applyStatus(Message $message, array $statusData): void
    {
        $this->withOwner(fn () => $this->statuses->apply($message, $statusData));
    }

    private function freshMessage(Message $message): Message
    {
        return Message::withoutGlobalScope('account')->findOrFail($message->id);
    }

    public function test_statuses_advance_and_record_timestamps(): void
    {
        $message = $this->createOutgoing('wamid.S1');
        $t1 = time() - 100;
        $t2 = time() - 50;

        $this->applyStatus($message, ['status' => 'delivered', 'timestamp' => (string) $t1]);
        $message = $this->freshMessage($message);
        $this->assertSame('delivered', $message->status);
        $this->assertNotEmpty($message->meta['delivered_at'] ?? null);

        $this->applyStatus($message, ['status' => 'read', 'timestamp' => (string) $t2]);
        $message = $this->freshMessage($message);
        $this->assertSame('read', $message->status);
        $this->assertNotEmpty($message->meta['read_at'] ?? null);
    }

    public function test_read_status_is_never_downgraded_by_a_late_sent_event(): void
    {
        $message = $this->createOutgoing('wamid.S2');

        $this->applyStatus($message, ['status' => 'read', 'timestamp' => (string) (time() - 10)]);
        $this->applyStatus($message, ['status' => 'sent', 'timestamp' => (string) time()]);
        $this->applyStatus($message, ['status' => 'delivered', 'timestamp' => (string) time()]);

        $this->assertSame('read', $this->freshMessage($message)->status);
    }

    public function test_customer_messages_are_never_rewritten_by_status_events(): void
    {
        $message = $this->createOutgoing('wamid.C1', 'customer');

        $this->applyStatus($message, ['status' => 'read', 'timestamp' => (string) time()]);

        $this->assertSame('received', $this->freshMessage($message)->status);
    }

    public function test_buffered_status_is_applied_once_the_outgoing_message_exists(): void
    {
        $this->withOwner(fn () => $this->statuses->buffer(
            'wamid.LATE1',
            ['status' => 'delivered', 'timestamp' => (string) time()],
            '222222',
        ));
        $this->assertSame(1, $this->withOwner(fn () => PendingMessageStatus::where('wamid', 'wamid.LATE1')->count()));

        $message = $this->createOutgoing('wamid.LATE1');
        $this->withOwner(fn () => $this->statuses->flushPending($message));

        $this->assertSame('delivered', $this->freshMessage($message)->status);
        $this->assertSame(0, $this->withOwner(fn () => PendingMessageStatus::where('wamid', 'wamid.LATE1')->count()));
    }
}
