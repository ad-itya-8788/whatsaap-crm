<?php

// Read receipt tests: opening a conversation clears the local unread counter
// immediately and sends the official Meta mark-as-read exactly once, which is
// what produces the customer-side blue ticks.

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Role;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReadReceiptTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE_ID = '222222';

    private User $owner;

    private Conversation $conversation;

    private Message $inbound;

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

        AccountContext::runFor($this->owner->id, function (): void {
            WhatsappConfig::create([
                'owner_id' => $this->owner->id,
                'phone_number_id' => self::PHONE_ID,
                'waba_id' => '111111',
                'access_token' => 'test-token',
                'status' => 'connected',
            ]);

            $contact = Contact::create([
                'owner_id' => $this->owner->id,
                'phone' => '919800000000',
                'phone_normalized' => '919800000000',
                'wa_user_id' => '919800000000',
                'name' => 'Test Customer',
            ]);
            $this->conversation = Conversation::create([
                'owner_id' => $this->owner->id,
                'contact_id' => $contact->id,
                'status' => 'open',
                'unread_count' => 1,
            ]);
            $this->inbound = Message::create([
                'owner_id' => $this->owner->id,
                'conversation_id' => $this->conversation->id,
                'sender_type' => 'customer',
                'content_type' => 'text',
                'content_text' => 'hello',
                'message_id' => 'wamid.IN1',
                'status' => 'received',
                'meta' => ['phone_number_id' => self::PHONE_ID],
            ]);
        });

        Http::fake(['https://graph.facebook.com/*' => Http::response(['success' => true], 200)]);
        Sanctum::actingAs($this->owner);
    }

    public function test_mark_read_clears_unread_and_sends_meta_read_receipt_once(): void
    {
        $response = $this->postJson("/api/app/conversations/{$this->conversation->id}/read", [
            'through_message_id' => $this->inbound->id,
        ]);

        $response->assertOk()->assertJson(['ok' => true, 'unread_count' => 0]);
        $this->assertSame(0, (int) $this->conversation->fresh()->unread_count);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/'.self::PHONE_ID.'/messages')
                && $request['messaging_product'] === 'whatsapp'
                && $request['status'] === 'read'
                && $request['message_id'] === 'wamid.IN1';
        });

        $meta = Message::withoutGlobalScope('account')->find($this->inbound->id)->meta;
        $this->assertNotEmpty($meta['read_receipt_sent_at'] ?? null);

        // Opening the conversation again must not send a duplicate receipt.
        $this->postJson("/api/app/conversations/{$this->conversation->id}/read", [
            'through_message_id' => $this->inbound->id,
        ])->assertOk();

        Http::assertSentCount(1);
    }

    public function test_mark_read_survives_meta_outage_without_failing_the_request(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response(['error' => ['message' => 'down']], 500)]);

        $response = $this->postJson("/api/app/conversations/{$this->conversation->id}/read", [
            'through_message_id' => $this->inbound->id,
        ]);

        // Local state is still cleared even when Meta cannot be reached.
        $response->assertOk()->assertJson(['ok' => true, 'unread_count' => 0]);
    }
}
