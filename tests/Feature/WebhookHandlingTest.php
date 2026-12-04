<?php

// Webhook handling tests: signature checks, per-change isolation (one failing
// change must not drop the rest of the payload), template events moving off
// the hot path onto the queue, and delivery statuses updating message state.

namespace Tests\Feature;

use App\Jobs\SyncTemplateWebhook;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Role;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\MessageStatusService;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WebhookHandlingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';

    private const WABA = '111111';

    private const PHONE_ID = '222222';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.whatsapp.app_secret' => self::SECRET]);
        // Keep dispatched inbound jobs on the (faked) queue instead of running inline.
        config(['queue.default' => 'database']);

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
                'waba_id' => self::WABA,
                'access_token' => 'test-token',
                'status' => 'connected',
            ]);
        });

        Queue::fake();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.FAKE', 'timestamp' => (string) time()]]], 200)]);
    }

    private function postWebhook(array $payload, ?string $signature = null): TestResponse
    {
        $body = json_encode($payload);
        $signature ??= 'sha256='.hash_hmac('sha256', $body, self::SECRET);

        return $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body);
    }

    private function entry(array ...$changes): array
    {
        return ['id' => self::WABA, 'changes' => $changes];
    }

    private function textChange(string $wamid, string $from, string $text): array
    {
        return [
            'field' => 'messages',
            'value' => [
                'metadata' => ['phone_number_id' => self::PHONE_ID],
                'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Test Customer']]],
                'messages' => [[
                    'id' => $wamid,
                    'from' => $from,
                    'timestamp' => (string) time(),
                    'type' => 'text',
                    'text' => ['body' => $text],
                ]],
            ],
        ];
    }

    private function statusChange(string $wamid, string $status): array
    {
        return [
            'field' => 'messages',
            'value' => [
                'metadata' => ['phone_number_id' => self::PHONE_ID],
                'statuses' => [[
                    'id' => $wamid,
                    'status' => $status,
                    'timestamp' => (string) time(),
                    'recipient_id' => '919800000000',
                ]],
            ],
        ];
    }

    private function createOutgoing(string $wamid, string $status = 'sent'): Message
    {
        return AccountContext::runFor($this->owner->id, function () use ($wamid, $status) {
            $contact = \App\Models\Contact::create([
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
                'sender_type' => 'agent',
                'content_type' => 'text',
                'content_text' => 'outgoing',
                'message_id' => $wamid,
                'status' => $status,
                'meta' => ['phone_number_id' => self::PHONE_ID],
            ]);
        });
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        $response = $this->postWebhook(['entry' => [$this->entry($this->textChange('wamid.A1', '919800000000', 'hi'))]], 'sha256=bad');

        $response->assertForbidden();
        $this->assertSame(0, Message::withoutGlobalScope('account')->count());
    }

    public function test_webhook_rejects_malformed_payload(): void
    {
        $body = json_encode(['nope' => true]);

        $response = $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET),
        ], $body);

        $response->assertStatus(400);
    }

    public function test_inbound_message_and_delivery_status_in_one_payload(): void
    {
        $outgoing = $this->createOutgoing('wamid.OUT1');

        $response = $this->postWebhook(['entry' => [
            $this->entry(
                $this->textChange('wamid.IN1', '919800000000', 'hello there'),
                $this->statusChange('wamid.OUT1', 'delivered'),
            ),
        ]]);

        $response->assertOk()->assertJson(['ok' => true]);

        $inbound = Message::withoutGlobalScope('account')->where('message_id', 'wamid.IN1')->first();
        $this->assertNotNull($inbound);
        $this->assertSame('customer', $inbound->sender_type);
        $this->assertSame('hello there', $inbound->content_text);
        $this->assertSame($this->owner->id, (int) $inbound->owner_id);

        $conversation = Conversation::withoutGlobalScope('account')->find($inbound->conversation_id);
        $this->assertSame(1, (int) $conversation->unread_count);

        $outgoing->refresh();
        $this->assertSame('delivered', $outgoing->status);
        $this->assertNotEmpty($outgoing->meta['delivered_at'] ?? null);
    }

    public function test_template_event_is_queued_and_never_touches_meta_inline(): void
    {
        $response = $this->postWebhook(['entry' => [
            $this->entry([
                'field' => 'message_template_status_update',
                'value' => ['event' => 'template_status_update', 'message_template_id' => 'tpl_1', 'status' => 'APPROVED'],
            ]),
        ]]);

        $response->assertOk()->assertJson(['ok' => true]);
        Queue::assertPushed(SyncTemplateWebhook::class);
        // The whole point: no Meta Graph call may happen inside the webhook request.
        Http::assertNothingSent();
    }

    public function test_one_failing_change_does_not_drop_the_rest_of_the_payload(): void
    {
        $this->createOutgoing('wamid.BAD');

        $statuses = \Mockery::mock(MessageStatusService::class);
        $statuses->shouldReceive('buffer')->andReturnNull();
        $statuses->shouldReceive('flushPending')->andReturnNull();
        $statuses->shouldReceive('apply')->andReturnUsing(function ($message, array $statusData): void {
            if (($statusData['id'] ?? null) === 'wamid.BAD') {
                throw new \RuntimeException('simulated provider/status failure');
            }
        });
        $this->app->instance(MessageStatusService::class, $statuses);

        $response = $this->postWebhook(['entry' => [
            $this->entry(
                $this->statusChange('wamid.BAD', 'read'),
                $this->textChange('wamid.GOOD', '919800000000', 'must still arrive'),
            ),
        ]]);

        // 503 tells Meta to retry only the failed part; the good change was persisted.
        $response->assertStatus(503);
        $this->assertNotNull(
            Message::withoutGlobalScope('account')->where('message_id', 'wamid.GOOD')->first()
        );
    }

    public function test_status_for_unknown_message_is_buffered_for_later(): void
    {
        $response = $this->postWebhook(['entry' => [
            $this->entry($this->statusChange('wamid.LATE', 'sent')),
        ]]);

        $response->assertOk();
        $this->assertSame(1, \App\Models\PendingMessageStatus::where('wamid', 'wamid.LATE')->count());
    }

    public function test_owner_isolation_unknown_connection_is_not_matched(): void
    {
        $response = $this->postWebhook(['entry' => [
            ['id' => '999999', 'changes' => [$this->textChange('wamid.X1', '919800000000', 'nope')]],
        ]]);

        // Unknown connection: retry requested, but nothing was stored.
        $response->assertStatus(503);
        $this->assertSame(0, Message::withoutGlobalScope('account')->count());
    }
}
