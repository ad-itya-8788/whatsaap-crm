<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\ApiMessageTracking;
use App\Services\MessageStatusService;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Schema;

class ApiEnquiryTrackingTest extends TestCase
{
    private ApiKey $key;

    protected function setUp(): void
    {
        parent::setUp();

        \App\Support\AccountContext::setOwnerId(1);
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:',
        ]);
        $this->artisan('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/0001_01_01_000009_create_contacts_table.php',
            'database/migrations/0001_01_01_000018_create_conversations_table.php',
            'database/migrations/0001_01_01_000019_create_messages_table.php',
            'database/migrations/0001_01_01_000032_create_api_keys_table.php',
            'database/migrations/2026_11_30_000500_create_enquiry_api_logs_table.php',
            'database/migrations/2026_11_30_000800_add_request_details_to_enquiry_api_logs.php',
        ]])->assertSuccessful();

        foreach (['api_keys', 'contacts', 'conversations', 'messages', 'enquiry_api_logs'] as $table) {
            Schema::table($table, fn ($blueprint) => $blueprint->unsignedBigInteger('owner_id')->nullable());
        }

        $this->key = ApiKey::create([
            'owner_id' => 1,
            'name' => 'External application',
            'key_prefix' => 'sample',
            'key_hash' => hash('sha256', 'sample-key'),
        ]);
    }

    public function test_early_provider_acceptance_links_the_log_and_survives_send_completion(): void
    {
        $log = ApiMessageTracking::start($this->key, 'enquiry', 'sample-enquiry', [
            'recipient_name' => 'Private name',
            'phone' => '+919876543210',
        ]);
        $this->assertSame('', $log->phone);
        $this->assertNull($log->recipient_name);

        $message = $this->message([
            'status' => 'sent',
            'message_id' => 'wamid.held',
            'provider_timestamp' => now(),
            'meta' => [
                'source' => 'api_enquiry',
                'api_key_id' => $this->key->id,
                'enquiry_id' => $log->enquiry_id,
                'api_report_initial_status' => 'pending',
            ],
        ]);
        $acceptedAt = now()->addSecond();
        app(MessageStatusService::class)->apply($message, ['status' => 'accepted', 'timestamp' => $acceptedAt->timestamp]);
        $this->assertSame('accepted', $log->refresh()->status);
        $this->assertSame($message->id, $log->message_id);

        ApiMessageTracking::finish($log, $message, httpStatus: 201);
        $this->assertSame('accepted', $log->refresh()->status);
        $this->assertSame('wamid.held', $log->whatsapp_message_id);
        $this->assertSame($acceptedAt->timestamp, $log->status_at->timestamp);
        $this->assertSame(201, $log->http_status);

        ApiMessageTracking::applyProviderStatus('wamid.held', 'failed', [
            'error_code' => '131049',
            'error_details' => 'Message for Private name and +919876543210 failed.',
        ]);
        $this->assertSame('failed', $log->refresh()->status);
        $this->assertSame(ApiMessageTracking::DELIVERY_FAILURE, $log->error_reason);
        $this->assertSame('131049', $log->error_code);
    }

    public function test_send_completion_records_pending_and_uses_the_safe_error_reason(): void
    {
        $log = ApiMessageTracking::start($this->key, 'enquiry', 'waiting-enquiry', []);
        $message = $this->message(['status' => 'sending']);
        ApiMessageTracking::finish($log, $message, httpStatus: 409);
        $this->assertSame('pending', $log->refresh()->status);

        $message->update(['status' => 'failed', 'error_details' => 'Private provider details']);
        ApiMessageTracking::finish($log, $message, 'WhatsApp rejected the message.', 'meta_error', 502);
        $this->assertSame('failed', $log->refresh()->status);
        $this->assertSame('WhatsApp rejected the message.', $log->error_reason);
        $this->assertSame('meta_error', $log->error_code);
    }

    private function message(array $attributes): Message
    {
        $contact = Contact::create(['owner_id' => 1]);
        $conversation = Conversation::create(['owner_id' => 1, 'contact_id' => $contact->id]);

        return Message::create($attributes + ['owner_id' => 1, 'conversation_id' => $conversation->id, 'sender_type' => 'bot']);
    }
}
