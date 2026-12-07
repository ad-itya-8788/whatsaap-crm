<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\MetaCloudApiService;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;

class WhatsAppConfigLifecycleTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('w', 32)),
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        $this->artisan('migrate')->assertSuccessful();

        $this->owner = $this->makeOwner('first-owner@example.test');
        $this->actingAs($this->owner, 'sanctum');
    }

    public function test_new_whatsapp_number_is_verified_and_saved_without_returning_credentials(): void
    {
        $this->fakeMetaSuccess();

        $response = $this->postJson('/api/app/whatsapp/config', $this->payload('100000001', '200000001'));

        $response->assertOk()
            ->assertJsonPath('status', 'connected')
            ->assertJsonPath('message', 'WhatsApp account connected successfully.')
            ->assertJsonMissingPath('access_token');
        $this->assertDatabaseHas('whatsapp_configs', [
            'owner_id' => $this->owner->id,
            'phone_number_id' => '100000001',
            'waba_id' => '200000001',
        ]);
    }

    public function test_duplicate_number_is_a_conflict_with_a_non_disclosing_message(): void
    {
        $otherOwner = $this->makeOwner('other-owner@example.test');
        $this->createConfig($otherOwner, '100000002');

        $this->mock(MetaCloudApiService::class, function (MockInterface $meta): void {
            $meta->shouldNotReceive('verifyPhoneNumber');
        });

        $this->postJson('/api/app/whatsapp/config', $this->payload('100000002', '200000002'))
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'This WhatsApp number is already connected to another account. Please disconnect it from that account before connecting it here.',
            );
        $this->assertDatabaseCount('whatsapp_configs', 1);
    }

    public function test_current_owner_can_update_its_existing_configuration(): void
    {
        $this->createConfig($this->owner, '100000003');
        $this->fakeMetaSuccess();

        $this->postJson('/api/app/whatsapp/config', $this->payload('100000003', '200000003', 'replacement-secret'))
            ->assertOk()
            ->assertJsonPath('message', 'WhatsApp configuration updated successfully.')
            ->assertJsonMissingPath('access_token');

        $this->assertDatabaseCount('whatsapp_configs', 1);
        $this->assertSame(
            'replacement-secret',
            WhatsappConfig::query()->where('owner_id', $this->owner->id)->firstOrFail()->access_token,
        );
    }

    public function test_disconnect_deletes_only_the_configuration_and_releases_the_number(): void
    {
        $this->createConfig($this->owner, '100000004');
        $otherOwner = $this->makeOwner('historical-owner@example.test');
        $broadcastId = DB::table('broadcasts')->insertGetId([
            'user_id' => $this->owner->id,
            'name' => 'Pending campaign',
            'status' => 'sending',
            'audience' => '[]',
            'owner_id' => $this->owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('contacts')->insert([
            'owner_id' => $this->owner->id,
            'name' => 'Historical contact',
            'phone' => '+15550000004',
            'phone_normalized' => '15550000004',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/app/whatsapp/config/disconnect')
            ->assertOk()
            ->assertJsonPath('status', 'disconnected');

        $this->assertDatabaseMissing('whatsapp_configs', ['owner_id' => $this->owner->id]);
        $this->assertDatabaseHas('contacts', [
            'owner_id' => $this->owner->id,
            'phone_normalized' => '15550000004',
        ]);
        $this->assertDatabaseHas('broadcasts', [
            'id' => $broadcastId,
            'owner_id' => $this->owner->id,
            'status' => 'paused',
            'last_error' => 'Paused because the WhatsApp account was disconnected. Reconnect it before resuming this campaign.',
        ]);

        $this->actingAs($otherOwner, 'sanctum');
        $this->fakeMetaSuccess();
        $this->postJson('/api/app/whatsapp/config', $this->payload('100000004', '200000004'))
            ->assertOk()
            ->assertJsonPath('status', 'connected');
        $this->assertDatabaseHas('whatsapp_configs', [
            'owner_id' => $otherOwner->id,
            'phone_number_id' => '100000004',
        ]);
        $this->assertDatabaseHas('contacts', [
            'owner_id' => $this->owner->id,
            'phone_normalized' => '15550000004',
        ]);
    }

    public function test_invalid_meta_credentials_return_validation_errors_without_saving(): void
    {
        $this->mock(MetaCloudApiService::class, function (MockInterface $meta): void {
            $meta->shouldReceive('verifyPhoneNumber')->once()->andReturn('Invalid OAuth access token.');
            $meta->shouldNotReceive('verifyWabaPhoneNumber');
        });

        $this->postJson('/api/app/whatsapp/config', $this->payload('100000005', '200000005'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone_number_id', 'access_token']);
        $this->assertDatabaseCount('whatsapp_configs', 0);
    }

    public function test_invalid_meta_ids_are_rejected_before_provider_calls(): void
    {
        $this->mock(MetaCloudApiService::class, function (MockInterface $meta): void {
            $meta->shouldNotReceive('verifyPhoneNumber');
            $meta->shouldNotReceive('verifyWabaPhoneNumber');
        });

        $this->postJson('/api/app/whatsapp/config', $this->payload('not-a-phone-id', '200000007'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone_number_id']);

        $this->postJson('/api/app/whatsapp/config', $this->payload('100000007', 'not-a-waba-id'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['waba_id']);

        $this->assertDatabaseCount('whatsapp_configs', 0);
    }

    public function test_config_and_health_reads_do_not_make_meta_requests(): void
    {
        $this->createConfig($this->owner, '100000008');
        $this->mock(MetaCloudApiService::class, function (MockInterface $meta): void {
            $meta->shouldNotReceive('verifyPhoneNumber');
        });

        $this->getJson('/api/app/whatsapp/config')->assertOk()->assertJsonPath('configured', true);
        $this->getJson('/api/app/whatsapp/health')->assertOk()->assertJsonPath('status', 'connected');
    }

    public function test_non_owner_cannot_disconnect_a_workspace_configuration(): void
    {
        $this->createConfig($this->owner, '100000006');
        $viewerRole = DB::table('roles')->insertGetId([
            'name' => 'Viewer',
            'slug' => 'viewer',
            'module_access' => '["settings"]',
        ]);
        $viewer = User::forceCreate([
            'name' => 'Viewer',
            'email' => 'viewer@example.test',
            'password' => 'fixture',
            'role_id' => $viewerRole,
            'owner_id' => $this->owner->id,
        ]);
        $this->actingAs($viewer, 'sanctum');

        $this->postJson('/api/app/whatsapp/config/disconnect')->assertForbidden();
        $this->assertDatabaseHas('whatsapp_configs', [
            'owner_id' => $this->owner->id,
            'phone_number_id' => '100000006',
        ]);
    }

    private function fakeMetaSuccess(): void
    {
        $this->mock(MetaCloudApiService::class, function (MockInterface $meta): void {
            $meta->shouldReceive('verifyPhoneNumber')->zeroOrMoreTimes()->andReturn(null);
            $meta->shouldReceive('verifyWabaPhoneNumber')->zeroOrMoreTimes()->andReturn(null);
            $meta->shouldReceive('subscribeApp')->zeroOrMoreTimes()->andReturn(null);
        });
    }

    private function makeOwner(string $email): User
    {
        $roleId = DB::table('roles')->where('slug', 'owner')->value('id');
        if (! $roleId) {
            $roleId = DB::table('roles')->insertGetId([
                'name' => 'Owner',
                'slug' => 'owner',
                'module_access' => '[]',
            ]);
        }

        return User::forceCreate([
            'name' => 'WhatsApp owner',
            'email' => $email,
            'password' => 'fixture',
            'role_id' => $roleId,
        ]);
    }

    private function createConfig(User $owner, string $phoneNumberId): WhatsappConfig
    {
        return WhatsappConfig::query()->create([
            'owner_id' => $owner->id,
            'phone_number_id' => $phoneNumberId,
            'waba_id' => '200000000',
            'access_token' => 'saved-secret',
            'status' => 'connected',
            'connected_at' => now(),
        ]);
    }

    private function payload(string $phoneNumberId, string $wabaId, string $token = 'test-secret'): array
    {
        return [
            'phone_number_id' => $phoneNumberId,
            'waba_id' => $wabaId,
            'access_token' => $token,
            'verify_token' => 'test-verify-token',
        ];
    }
}
