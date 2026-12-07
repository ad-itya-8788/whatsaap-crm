<?php

namespace Tests\Feature;

use App\Events\MessageCreated;
use App\Events\MessageStatusChanged;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

class MessagingLifecycleTest extends TestCase
{
    private User $owner;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.whatsapp.app_secret' => 'fixture-webhook-secret',
        ]);
        $this->artisan('migrate')->assertSuccessful();
        Http::preventStrayRequests();
        Event::fake([MessageCreated::class, MessageStatusChanged::class]);

        $role = DB::table('roles')->insertGetId(['name' => 'Owner', 'slug' => 'owner', 'module_access' => '[]']);
        $this->owner = User::forceCreate(['name' => 'Test owner', 'email' => 'owner@example.test', 'password' => 'fixture', 'role_id' => $role]);
        $this->conversation = AccountContext::runFor($this->owner->id, function () {
            WhatsappConfig::create(['phone_number_id' => '123', 'waba_id' => '456', 'status' => 'connected', 'access_token' => 'fixture']);
            $contact = Contact::create(['phone' => '+15005550006', 'phone_normalized' => '15005550006', 'name' => 'Test contact']);

            return Conversation::create(['contact_id' => $contact->id, 'status' => 'open', 'last_inbound_at' => now()]);
        });
        $this->actingAs($this->owner);
    }

    public function test_early_receipt_and_duplicate_send_preserve_the_read_status(): void
    {
        $send = [
            'content_type' => 'text',
            'content_text' => 'Hello 👋',
            'idempotency_key' => 'early-receipt',
        ];
        Http::fake(function (Request $request) {
            $reference = $request['biz_opaque_callback_data'];
            $this->receipt($reference, 'read', 'wamid.early');

            return Http::response(['messages' => [['id' => 'wamid.early']]]);
        });
        $route = "/api/app/conversations/{$this->conversation->id}/messages";
        $response = $this->postJson($route, $send)->assertSuccessful()->assertJsonPath('status', 'read');
        $this->assertStringContainsString('meta_send;dur=', $response->headers->get('Server-Timing'));
        $this->postJson($route, $send)->assertOk()->assertJsonPath('status', 'read');
        $this->receipt('', 'delivered', 'wamid.early');
        $this->receipt('', 'read', 'wamid.early');

        Http::assertSentCount(1);
        Event::assertDispatched(MessageCreated::class, fn ($event) => $event->recipients === [$this->owner->id]);
        $this->assertDatabaseHas('messages', ['status' => 'read', 'message_id' => 'wamid.early']);
        $this->assertDatabaseCount('messages', 1);

        $otherOwner = User::forceCreate([
            'name' => 'Other owner', 'email' => 'other@example.test', 'password' => 'fixture', 'role_id' => $this->owner->role_id,
        ]);
        $this->actingAs($otherOwner)->postJson($route, $send)->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_timeout_replays_the_same_attempt_and_a_later_webhook_recovers_delivery(): void
    {
        $reference = null;
        Http::fake(function (Request $request) use (&$reference) {
            $reference = $request['biz_opaque_callback_data'];
            throw new \Illuminate\Http\Client\ConnectionException('fixture timeout');
        });
        $route = "/api/app/conversations/{$this->conversation->id}/messages";
        $data = ['content_type' => 'text', 'content_text' => 'Timeout fixture', 'idempotency_key' => 'timeout-attempt'];
        $this->postJson($route, $data)->assertStatus(502)->assertJsonPath('data.status', 'pending');
        $this->receipt($reference, 'delivered', 'wamid.recovered');
        $this->postJson($route, $data)->assertOk()
            ->assertJsonPath('message_id', 'wamid.recovered')->assertJsonPath('status', 'delivered');
        $this->assertDatabaseCount('messages', 1);
    }

    public function test_attachment_keeps_filename_size_and_caption_through_upload(): void
    {
        Http::fake([
            '*/123/media' => Http::response(['id' => 'fixture-media']),
            '*/123/messages' => Http::response(['messages' => [['id' => 'wamid.document']]]),
        ]);
        $file = UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.7\n");
        $route = "/api/app/conversations/{$this->conversation->id}/messages";
        $this->post($route, [
            'content_type' => 'document', 'content_text' => 'Invoice attached', 'idempotency_key' => 'invoice', 'file' => $file,
        ], ['Accept' => 'application/json'])->assertSuccessful()
            ->assertJsonPath('filename', 'invoice.pdf')
            ->assertJsonPath('meta.file_size', $file->getSize())
            ->assertJsonPath('media_url', 'fixture-media');
        Event::assertDispatched(MessageCreated::class, fn ($event) =>
            $event->message['filename'] === 'invoice.pdf' && empty($event->message['media_url']));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && $request['document']['caption'] === 'Invoice attached' && $request['document']['id'] === 'fixture-media');
        Http::assertSentCount(2);
    }

    #[DataProvider('supportedAttachments')]
    public function test_supported_attachments_reach_meta(string $type, string $name, string $mime, int $kilobytes): void
    {
        Http::fake([
            '*/123/media' => Http::response(['id' => 'fixture-media']),
            '*/123/messages' => Http::response(['messages' => [['id' => 'wamid.attachment']]]),
        ]);
        $this->post("/api/app/conversations/{$this->conversation->id}/messages", [
            'content_type' => $type,
            'idempotency_key' => 'attachment-fixture',
            'file' => UploadedFile::fake()->create($name, $kilobytes, $mime),
        ], ['Accept' => 'application/json'])->assertSuccessful()
            ->assertJsonPath('filename', $name)
            ->assertJsonPath('meta.file_size', $kilobytes * 1024);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && $request[$type]['id'] === 'fixture-media' && ($type !== 'audio' || $request['audio']['voice'] === true));
    }

    public static function supportedAttachments(): array
    {
        return [
            ['image', 'photo.png', 'image/png', 5 * 1024],
            ['video', 'video.mp4', 'video/mp4', 16 * 1024],
            ['audio', 'voice.ogg', 'audio/ogg', 16 * 1024],
            ['document', 'workbook.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 100 * 1024],
        ];
    }

    public function test_incoming_webhook_updates_the_inbox_and_broadcasts_to_authorized_members(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $viewerRole = DB::table('roles')->insertGetId(['name' => 'Viewer', 'slug' => 'viewer', 'module_access' => '["inbox"]']);
        $viewer = User::forceCreate(['name' => 'Viewer', 'email' => 'viewer@example.test', 'password' => 'fixture', 'role_id' => $viewerRole, 'owner_id' => $this->owner->id]);
        $other = User::forceCreate(['name' => 'Other owner', 'email' => 'outsider@example.test', 'password' => 'fixture', 'role_id' => $this->owner->role_id]);
        $outsider = User::forceCreate(['name' => 'Outsider', 'email' => 'outside-viewer@example.test', 'password' => 'fixture', 'role_id' => $viewerRole, 'owner_id' => $other->id]);
        $this->webhook(['messages' => [[
            'id' => 'wamid.incoming', 'from' => '15005550006', 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => 'Inbound fixture'],
        ]]]);
        $this->assertDatabaseHas('conversations', [
            'id' => $this->conversation->id, 'last_message_text' => 'Inbound fixture', 'unread_count' => 1,
        ]);
        Event::assertDispatched(MessageCreated::class, fn ($event) =>
            $event->message['message_id'] === 'wamid.incoming'
            && in_array($viewer->id, $event->recipients, true) && ! in_array($outsider->id, $event->recipients, true));
    }

    private function receipt(string $reference, string $status, string $wamid): void
    {
        $this->webhook(['statuses' => [[
            'id' => $wamid, 'status' => $status, 'timestamp' => (string) now()->timestamp,
            'biz_opaque_callback_data' => $reference,
        ]]]);
    }

    private function webhook(array $value): void
    {
        $payload = json_encode(['entry' => [['id' => '456', 'changes' => [[
            'field' => 'messages',
            'value' => ['metadata' => ['phone_number_id' => '123']] + $value,
        ]]]]], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/whatsapp/webhook', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'fixture-webhook-secret'),
        ], content: $payload)->assertOk();
    }
}
