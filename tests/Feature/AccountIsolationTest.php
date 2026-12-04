<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Events\MessageCreated;
use App\Jobs\ProcessInboundMessage;
use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\WhatsappConfig;
use App\Models\Role;
use App\Models\Tag;
use App\Models\User;
use App\Services\RealtimePayload;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class AccountIsolationTest extends TestCase
{
    private User $ownerA;

    private User $ownerB;

    private User $agentA;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
        ]);

        $this->artisan('migrate', ['--path' => ['database/migrations']])->assertSuccessful();

        $ownerRole = Role::query()->where('slug', 'owner')->firstOrFail();
        $agentRole = Role::query()->where('slug', 'agent')->firstOrFail();

        $this->ownerA = User::create([
            'name' => 'Aayojan',
            'email' => 'owner-a@example.com',
            'password' => 'password',
            'role_id' => $ownerRole->id,
        ]);
        $this->ownerB = User::create([
            'name' => 'Aditya',
            'email' => 'owner-b@example.com',
            'password' => 'password',
            'role_id' => $ownerRole->id,
        ]);
        $this->agentA = User::create([
            'owner_id' => $this->ownerA->id,
            'name' => 'Agent A',
            'email' => 'agent-a@example.com',
            'password' => 'password',
            'role_id' => $agentRole->id,
        ]);
    }

    public function test_models_fail_closed_without_workspace_context(): void
    {
        Contact::create(['owner_id' => $this->ownerA->id, 'name' => 'Private']);
        $this->assertSame(0, Contact::count());
        $this->assertSame(1, Contact::withoutGlobalScope('account')->count());
    }

    public function test_resolved_ownership_and_eager_loaded_realtime_payloads_do_not_repeat_queries(): void
    {
        $this->assertSame($this->ownerA->id, AccountContext::resolve($this->agentA)->id);
        $ownership = ['owner_id' => $this->ownerA->id];
        $contact = Contact::create($ownership + ['name' => 'Known contact']);
        $conversation = Conversation::create($ownership + ['contact_id' => $contact->id, 'status' => 'open']);
        $conversation = Conversation::with(['contact.tags', 'assignedAgent:id,name,avatar_url'])
            ->withCount('notes')->findOrFail($conversation->id);

        DB::enableQueryLog();
        try {
            $this->assertSame($this->ownerA->id, AccountContext::resolve($this->agentA)->id);
            $this->assertSame($this->ownerA->id, AccountContext::ownerIdFor($this->agentA));
            $this->assertSame(0, app(RealtimePayload::class)->conversation($conversation)['notes_count']);
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_stale_browser_session_and_owner_membership_links_do_not_leak(): void
    {
        $this->ownerB->update(['owner_id' => $this->ownerA->id]);

        $this->actingAs($this->ownerA, 'sanctum')
            ->getJson('/api/app/agents?assignment_picker=1')
            ->assertOk()->assertJsonMissing(['name' => 'Aditya']);

        $this->actingAs($this->ownerB, 'sanctum')
            ->withHeader('X-CRM-Session', $this->ownerA->id.':'.$this->ownerA->id)
            ->getJson('/api/app/agents?assignment_picker=1')
            ->assertUnauthorized();
    }

    public function test_contacts_and_duplicate_phone_numbers_are_isolated_per_account(): void
    {
        $contactA = $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/app/contacts', ['name' => 'Contact A', 'phone' => '+919876543210'])
            ->assertCreated()
            ->json();

        $contactB = $this->actingAs($this->ownerB, 'sanctum')
            ->postJson('/api/app/contacts', ['name' => 'Contact B', 'phone' => '+919876543210'])
            ->assertCreated()
            ->json();

        $this->assertNotSame($contactA['id'], $contactB['id']);
        $this->assertSame($this->ownerA->id, Contact::withoutGlobalScope('account')->find($contactA['id'])->owner_id);
        $this->assertSame($this->ownerB->id, Contact::withoutGlobalScope('account')->find($contactB['id'])->owner_id);

        $this->actingAs($this->ownerA, 'sanctum')
            ->getJson('/api/app/contacts/'.$contactB['id'])
            ->assertNotFound();

        $this->actingAs($this->agentA, 'sanctum')
            ->getJson('/api/app/contacts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $contactA['id']);

        $token = 'wacrm_live_'.bin2hex(random_bytes(32));
        ApiKey::create([
            'owner_id' => $this->ownerA->id,
            'created_by' => $this->ownerA->id,
            'name' => 'Owner A key',
            'key_prefix' => substr($token, 0, 16),
            'key_hash' => hash('sha256', $token),
            'scopes' => ['contacts:read'],
            'is_active' => true,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/contacts/'.$contactB['id'])
            ->assertNotFound();

        $this->withToken($token)
            ->getJson('/api/v1/contacts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $contactA['id']);
    }

    public function test_chat_assignment_templates_broadcast_exports_and_connections_are_scoped(): void
    {
        $records = [];
        foreach ([$this->ownerA, $this->ownerB] as $owner) {
            $tenant = ['owner_id' => $owner->id];
            $contact = Contact::create($tenant + ['name' => $owner->name, 'phone' => '+919876543212']);
            $chat = Conversation::create($tenant + ['contact_id' => $contact->id]);
            $template = MessageTemplate::create($tenant + ['name' => 'template_'.$owner->id, 'language' => 'en']);
            $broadcast = Broadcast::create($tenant + ['name' => $owner->name.' campaign', 'template_id' => $template->id, 'audience' => []]);
            $config = WhatsappConfig::create($tenant + [
                'phone_number_id' => (string) (1000 + $owner->id),
                'waba_id' => (string) (2000 + $owner->id),
                'access_token' => 'test-secret-'.$owner->id,
                'status' => 'connected',
            ]);
            $records[] = [$chat, $template, $broadcast, $config];
        }
        foreach ([$this->ownerA, $this->ownerB] as $index => $owner) {
            [$chat, , , $config] = $records[$index];
            [$foreignChat, $foreignTemplate, $foreignBroadcast] = $records[1 - $index];
            $otherOwner = [$this->ownerB, $this->ownerA][$index];

            $this->actingAs($owner, 'sanctum');
            $this->getJson('/api/app/conversations/'.$chat->id)->assertOk();
            $this->getJson('/api/app/conversations/'.$foreignChat->id)->assertNotFound();
            $this->deleteJson('/api/app/conversations/'.$foreignChat->id)->assertNotFound();
            $this->patchJson('/api/app/conversations/'.$chat->id.'/assign', ['assignee_id' => $otherOwner->id])->assertNotFound();
            $this->deleteJson('/api/app/whatsapp/templates/'.$foreignTemplate->id)->assertNotFound();
            $this->getJson('/api/app/broadcasts/'.$foreignBroadcast->id.'/export')->assertNotFound();
            $this->getJson('/api/app/whatsapp/status')->assertOk()
                ->assertJsonMissing(['access_token' => $config->access_token]);
        }
    }

    public function test_signed_webhook_requires_a_matching_waba_and_phone_number(): void
    {
        $secret = bin2hex(random_bytes(16));
        config(['services.whatsapp.app_secret' => $secret, 'queue.default' => 'database']);
        Bus::fake([ProcessInboundMessage::class]);
        Event::fake([MessageCreated::class]);

        foreach ([$this->ownerA, $this->ownerB] as $owner) {
            WhatsappConfig::create([
                'owner_id' => $owner->id,
                'phone_number_id' => (string) (1000 + $owner->id),
                'waba_id' => (string) (2000 + $owner->id),
                'access_token' => bin2hex(random_bytes(16)),
                'status' => 'connected',
                'mirror_inbound_media' => false,
            ]);
        }

        $providerTimestamp = (string) now()->timestamp;
        $deliver = function (User $wabaOwner, User $phoneOwner, string $wamid = 'wamid.workspace-test', string $text = 'First message') use ($secret, $providerTimestamp) {
            $body = json_encode(['entry' => [[
                'id' => (string) (2000 + $wabaOwner->id),
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => (string) (1000 + $phoneOwner->id)],
                        'messages' => [[
                            'id' => $wamid,
                            'from' => '919876543219',
                            'timestamp' => $providerTimestamp,
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]]], JSON_THROW_ON_ERROR);

            return $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
            ], $body);
        };

        $deliver($this->ownerA, $this->ownerB)->assertOk();
        $this->assertDatabaseMissing('messages', ['message_id' => 'wamid.workspace-test']);
        DB::beginTransaction();
        $deliver($this->ownerA, $this->ownerA)->assertOk();
        Event::assertNotDispatched(MessageCreated::class);
        Bus::assertNotDispatched(ProcessInboundMessage::class);
        DB::rollBack();
        $this->assertDatabaseMissing('messages', ['message_id' => 'wamid.workspace-test']);

        $deliver($this->ownerA, $this->ownerA)->assertOk();
        $deliver($this->ownerA, $this->ownerA)->assertOk();
        Event::assertDispatchedTimes(MessageCreated::class, 1);
        Event::assertDispatched(MessageCreated::class, fn ($event) =>
            $event->broadcastOn()[0]->name === 'private-inbox-activity.'.$this->ownerA->id.'.'.$this->ownerA->id
            && $event->conversation['unread_count'] === 1
            && $event->conversation['last_message_text'] === 'First message'
            && $event->conversation['last_message_at'] !== null
        );
        Bus::assertDispatchedTimes(ProcessInboundMessage::class, 1);
        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseHas('conversations', ['owner_id' => $this->ownerA->id, 'unread_count' => 1]);
        $this->assertDatabaseHas('messages', ['message_id' => 'wamid.workspace-test', 'owner_id' => $this->ownerA->id]);
        $this->assertDatabaseMissing('messages', ['message_id' => 'wamid.workspace-test', 'owner_id' => $this->ownerB->id]);

        $deliver($this->ownerA, $this->ownerA, 'wamid.next-message', 'Latest preview')->assertOk();
        $this->assertDatabaseHas('conversations', [
            'owner_id' => $this->ownerA->id, 'unread_count' => 2, 'last_message_text' => 'Latest preview',
        ]);
    }

    public function test_inbox_send_uses_workspace_connection_and_retries_without_sending_twice(): void
    {
        $ownership = ['owner_id' => $this->ownerA->id];
        WhatsappConfig::create($ownership + [
            'phone_number_id' => '123456', 'waba_id' => '234567',
            'access_token' => 'inbox-send-test-token', 'status' => 'connected',
        ]);
        $contact = Contact::create($ownership + ['phone' => '+15550001234', 'phone_normalized' => '+15550001234']);
        $chat = Conversation::create($ownership + ['contact_id' => $contact->id, 'last_inbound_at' => now()]);
        config(['services.whatsapp.host' => 'graph.facebook.com']);
        Http::preventStrayRequests();
        Http::fake(['*/*/123456/messages' => Http::response(['messages' => [['id' => 'wamid.inbox-send']]])]);

        $this->actingAs($this->ownerA, 'sanctum');
        $path = '/api/app/conversations/'.$chat->id.'/messages';
        $payload = ['content_type' => 'text', 'content_text' => 'Inbox reply', 'idempotency_key' => 'test-inbox-reply'];
        $id = $this->postJson($path, $payload)->assertSuccessful()
            ->assertJsonPath('status', 'sent')->assertJsonPath('meta.phone_number_id', '123456')->json('id');
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('id', $id);

        Http::assertSentCount(1);
        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseHas('conversations', ['id' => $chat->id, 'last_message_text' => 'Inbox reply']);
    }

    public function test_status_webhook_updates_only_the_matching_connections_message(): void
    {
        $secret = bin2hex(random_bytes(16));
        config(['services.whatsapp.app_secret' => $secret]);
        foreach ([$this->ownerA, $this->ownerB] as $owner) {
            $ownership = ['owner_id' => $owner->id];
            $phoneId = (string) (1000 + $owner->id);
            WhatsappConfig::create($ownership + [
                'phone_number_id' => $phoneId, 'waba_id' => (string) (2000 + $owner->id),
                'access_token' => bin2hex(random_bytes(16)), 'status' => 'connected',
            ]);
            $contact = Contact::create($ownership);
            $chat = Conversation::create($ownership + ['contact_id' => $contact->id]);
            Message::create($ownership + [
                'conversation_id' => $chat->id, 'message_id' => 'wamid.status-test',
                'sender_type' => 'agent', 'status' => 'sent', 'meta' => ['phone_number_id' => $phoneId],
            ]);
        }

        $body = json_encode(['entry' => [[
            'id' => (string) (2000 + $this->ownerA->id),
            'changes' => [['field' => 'messages', 'value' => [
                'metadata' => ['phone_number_id' => (string) (1000 + $this->ownerA->id)],
                'statuses' => [['id' => 'wamid.status-test', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp]],
            ]]],
        ]]], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ], $body)->assertOk();

        $this->assertDatabaseCount('messages', 2);
        $this->assertDatabaseHas('messages', ['owner_id' => $this->ownerA->id, 'status' => 'delivered']);
        $this->assertDatabaseHas('messages', ['owner_id' => $this->ownerB->id, 'status' => 'sent']);
    }

    public function test_private_reverb_channel_authorizes_only_its_workspace_member(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        $user = $this->agentA;
        $this->actingAs($user, 'web');
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '123.456', 'channel_name' => "private-inbox-activity.{$this->ownerA->id}.{$user->id}",
        ])->assertOk()->assertJsonStructure(['auth']);
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '123.456', 'channel_name' => "private-inbox-activity.{$this->ownerB->id}.{$user->id}",
        ])->assertForbidden();
    }

    public function test_member_avatar_is_served_only_inside_its_workspace(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $path = 'private-avatars/'.$this->ownerA->id.'/'.$this->agentA->id.'/avatar.png';
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, 'avatar');
        $this->agentA->update(['avatar_url' => $path]);
        $url = '/api/app/member-avatars/'.$this->agentA->id;

        $this->actingAs($this->ownerB, 'sanctum')->get($url)->assertNotFound();
        $this->actingAs($this->ownerA, 'sanctum')->get($url)->assertOk();
        $this->artisan('workspaces:audit-ownership')->assertSuccessful();
    }

    public function test_enquiry_test_proxy_rejects_another_workspaces_configured_key(): void
    {
        $token = 'wacrm_live_'.bin2hex(random_bytes(32));
        ApiKey::create([
            'owner_id' => $this->ownerA->id,
            'created_by' => $this->ownerA->id,
            'name' => 'Enquiry testing',
            'key_prefix' => substr($token, 0, 16),
            'key_hash' => hash('sha256', $token),
            'scopes' => ['enquiries:send'],
            'is_active' => true,
        ]);
        config(['services.enquiry_test.api_key' => $token]);

        $this->actingAs($this->ownerB, 'web')->getJson('/settings/enquiry-test/types')->assertForbidden();
    }

    public function test_tags_can_share_names_across_accounts_but_remain_isolated(): void
    {
        $tagA = $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/app/tags', ['name' => 'VIP', 'color' => '#111111'])
            ->assertCreated()
            ->json();

        $tagB = $this->actingAs($this->ownerB, 'sanctum')
            ->postJson('/api/app/tags', ['name' => 'VIP', 'color' => '#222222'])
            ->assertCreated()
            ->json();

        $this->assertNotSame($tagA['id'], $tagB['id']);
        $this->assertSame($this->ownerA->id, Tag::withoutGlobalScope('account')->find($tagA['id'])->owner_id);
        $this->assertSame($this->ownerB->id, Tag::withoutGlobalScope('account')->find($tagB['id'])->owner_id);

        $this->actingAs($this->ownerB, 'sanctum')
            ->getJson('/api/app/tags')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $tagB['id']);
    }

    public function test_agent_directory_presence_and_reports_do_not_expose_other_accounts(): void
    {
        $this->ownerA->forceFill(['last_seen_at' => now(), 'presence_status' => 'online'])->save();
        $this->ownerB->forceFill(['last_seen_at' => now(), 'presence_status' => 'online'])->save();

        $this->actingAs($this->agentA, 'sanctum')
            ->getJson('/api/app/agents')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonMissing(['id' => $this->ownerB->id]);

        $presence = $this->actingAs($this->agentA, 'sanctum')
            ->getJson('/api/app/presence')
            ->assertOk()
            ->json();
        $this->assertArrayNotHasKey((string) $this->ownerB->id, $presence);

        $this->actingAs($this->ownerA, 'sanctum')
            ->getJson('/api/app/reports/agents')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonMissing(['user_id' => $this->ownerB->id]);
    }
}
