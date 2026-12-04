<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Contact;
use App\Models\Role;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase;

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
            'name' => 'Owner A',
            'email' => 'owner-a@example.com',
            'password' => 'password',
            'role_id' => $ownerRole->id,
        ]);
        $this->ownerB = User::create([
            'name' => 'Owner B',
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
