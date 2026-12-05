<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Models\WhatsappConfig;
use Database\Seeders\PermissionCatalogSeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

class SignupOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_signup_creates_a_verified_owner_workspace_and_supports_skipping(): void
    {
        $this->seed(PermissionCatalogSeeder::class);
        Notification::fake();
        $headers = ['Sec-Fetch-Site' => 'same-origin'];
        $payload = [
            'name' => 'Customer', 'business_name' => 'New Workspace', 'email' => 'customer@example.test',
            'password' => 'LongerPassword123', 'password_confirmation' => 'LongerPassword123',
            'terms' => true, 'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ];
        $this->postJson('/api/register', array_replace($payload, ['terms' => false]), $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('terms');
        $response = $this->postJson('/api/register', $payload, $headers)->assertCreated()
            ->assertJsonPath('user.role', 'owner')->assertJsonPath('user.is_super_admin', false);
        $owner = User::findOrFail($response->json('user.id'));
        $this->assertDatabaseHas('organizations', ['owner_user_id' => $owner->id, 'name' => 'New Workspace']);
        Notification::assertSentTo($owner, VerifyEmail::class);
        $this->actingAs($owner)->getJson('/api/app/contacts')->assertForbidden();
        $this->get('/dashboard')->assertRedirect('/email/verify');
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(15), [
            'id' => $owner->id, 'hash' => sha1($owner->email),
        ]);
        $this->get($url)->assertRedirect('/');
        $this->assertTrue($owner->fresh()->hasVerifiedEmail());
        $this->actingAs($owner->fresh())->get('/')->assertRedirect('/onboarding/whatsapp');
        $this->postJson('/onboarding/whatsapp/skip')->assertNoContent();
        $this->actingAs($owner->fresh())->getJson('/api/app/contacts')->assertOk();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId())
            ->postJson('/api/logout', [], $headers)->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->postJson('/api/register', $payload, $headers)->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/login', ['email' => $owner->email, 'password' => $payload['password']], $headers)->assertOk();
    }

    public function test_mocked_meta_connection_encrypts_tokens_and_refuses_cross_tenant_reuse(): void
    {
        config([
            'services.whatsapp.app_id' => '999', 'services.whatsapp.app_secret' => 'test-app-secret',
            'services.whatsapp.embedded_signup_config_id' => '666', 'services.whatsapp.verify_token' => 'test-webhook-token',
        ]);
        $this->seed(PermissionCatalogSeeder::class);
        $first = $this->makeOwner('first');
        $other = $this->makeOwner('other');
        Http::preventStrayRequests();
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'meta-business-token']),
            '*/debug_token*' => Http::response(['data' => [
                'is_valid' => true, 'app_id' => '999',
                'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging'],
            ]]),
            '*/111/phone_numbers*' => Http::response(['data' => [['id' => '222']]]),
            '*/111/subscribed_apps*' => Http::response(['success' => true, 'data' => [['id' => '999']]]),
            '*/222/register*' => Http::response(['success' => true]),
            '*/222?*' => Http::response(['id' => '222', 'status' => 'DISCONNECTED']),
        ]);
        $path = '/onboarding/whatsapp';
        $nonce = $this->actingAs($first)->postJson("$path/attempt")->assertOk()->json('nonce');
        $payload = ['nonce' => $nonce, 'code' => 'one-time-code', 'waba_id' => '111', 'phone_number_id' => '222'];
        $this->postJson("$path/connect", $payload)->assertOk()
            ->assertJsonPath('status', 'connected')->assertJsonMissing(['access_token' => 'meta-business-token']);
        $config = WhatsappConfig::forOwner($first->id)->firstOrFail();
        $this->assertSame('meta-business-token', $config->access_token);
        $this->assertNotSame('meta-business-token', $config->getRawOriginal('access_token'));
        $this->postJson("$path/connect", $payload)->assertUnprocessable();
        $newNonce = $this->actingAs($other)->postJson("$path/attempt")->assertOk()->json('nonce');
        $this->postJson("$path/connect", array_replace($payload, ['nonce' => $newNonce]))->assertConflict();
        $this->assertFalse(WhatsappConfig::forOwner($other->id)->exists());

        $this->actingAs($first)->postJson('/api/app/whatsapp/config/disconnect')->assertOk();
        $this->assertSame('disconnected', $config->fresh()->status);
        $newNonce = $this->postJson("$path/attempt")->assertOk()->json('nonce');
        $this->postJson("$path/connect", array_replace($payload, ['nonce' => $newNonce, 'code' => 'reconnect-code']))->assertOk();
        $this->assertSame(1, WhatsappConfig::forOwner($first->id)->count());
    }

    public function test_webhook_signature_routing_and_deduplication(): void
    {
        config(['services.whatsapp.app_secret' => 'webhook-test-secret']);
        Bus::fake();
        $this->seed(PermissionCatalogSeeder::class);
        $first = $this->makeOwner('webhook-first');
        $other = $this->makeOwner('webhook-other');
        foreach ([[$first, '222'], [$other, '333']] as [$owner, $number]) {
            WhatsappConfig::create([
                'owner_id' => $owner->id, 'waba_id' => '111', 'phone_number_id' => $number,
                'access_token' => 'encrypted-test-token', 'status' => 'connected',
            ]);
        }
        $body = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => '111', 'changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp',
                'metadata' => ['phone_number_id' => '222'],
                'messages' => [[
                    'from' => '15551230000', 'id' => 'wamid.signupfixture', 'timestamp' => (string) now()->timestamp,
                    'type' => 'text', 'text' => ['body' => 'Hello from WhatsApp'],
                ]],
            ]]]]],
        ], JSON_THROW_ON_ERROR);
        $send = fn ($signature) => $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body);
        $send('invalid-signature')->assertForbidden();
        $signature = 'sha256='.hash_hmac('sha256', $body, 'webhook-test-secret');
        $send($signature)->assertOk();
        $send($signature)->assertOk();
        $this->assertSame(1, Message::forOwner($first->id)->where('message_id', 'wamid.signupfixture')->count());
        $this->assertFalse(Message::forOwner($other->id)->where('message_id', 'wamid.signupfixture')->exists());
    }

    private function makeOwner(string $name): User
    {
        $owner = User::create([
            'name' => $name, 'email' => "$name@example.test", 'password' => 'LongerPassword123',
            'role_id' => Role::query()->where('slug', 'owner')->whereNull('owner_id')->value('id'),
            'is_active' => true,
        ]);
        Organization::create(['owner_user_id' => $owner->id, 'name' => $name]);

        return $owner;
    }
}
