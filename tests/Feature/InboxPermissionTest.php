<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Organization;
use App\Models\PermissionDefinition;
use App\Models\Role;
use App\Models\User;
use App\Services\PlatformPermissionBootstrap;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InboxPermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbox_view_loads_workspace_threads_and_blocks_mutations(): void
    {
        PlatformPermissionBootstrap::sync();
        [$owner] = $this->workspace('first');
        [$otherOwner] = $this->workspace('second');
        $view = PermissionDefinition::query()->where(['module_key' => 'inbox', 'action_key' => 'view'])->firstOrFail();

        $result = $this->actingAs($owner)->postJson('/api/app/roles', [
            'name' => 'Inbox observer', 'permission_ids' => [$view->id],
        ])->assertCreated();

        $viewer = User::create([
            'name' => 'Inbox observer', 'email' => 'observer@example.test', 'password' => 'some-test-password',
            'owner_id' => $owner->id, 'role_id' => $result->json('id'), 'is_active' => true,
        ]);
        [$assigned, $message] = $this->thread($owner, $viewer->id, 'Assigned contact');
        [$unassigned] = $this->thread($owner, null, 'Unassigned contact');
        [$assignedToOwner] = $this->thread($owner, $owner->id, 'Owner contact');
        [$foreign] = $this->thread($otherOwner, null, 'Foreign contact');

        $this->actingAs($viewer)->get('/inbox')->assertOk();
        $this->getJson('/api/user')->assertOk()->assertJsonPath('user.permissions.inbox', ['view']);
        $this->getJson('/api/app/conversations')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonFragment(['name' => 'Assigned contact'])
            ->assertJsonFragment(['name' => 'Unassigned contact'])
            ->assertJsonFragment(['name' => 'Owner contact'])
            ->assertJsonMissing(['name' => 'Foreign contact']);
        $path = "/api/app/conversations/{$assigned->id}";
        foreach ([$assigned, $unassigned, $assignedToOwner] as $visible) {
            $this->getJson("/api/app/conversations/{$visible->id}")->assertOk();
            $this->getJson("/api/app/conversations/{$visible->id}/messages")->assertOk()
                ->assertJsonFragment(['content_text' => 'Visible message']);
            $this->getJson("/api/app/conversations/{$visible->id}/notes")->assertOk();
        }
        $this->getJson("/api/app/realtime/sync?conversation_id={$unassigned->id}")->assertOk()
            ->assertJsonCount(3, 'conversations')->assertJsonCount(1, 'messages');
        $this->getJson("/api/app/conversations/{$foreign->id}")->assertNotFound();
        $this->getJson("/api/app/conversations/{$foreign->id}/messages")->assertNotFound();
        $this->getJson("/api/app/realtime/sync?conversation_id={$foreign->id}")->assertUnprocessable();

        foreach ([
            ['POST', "$path/messages"], ['POST', "$path/typing"], ['POST', "$path/read"],
            ['PATCH', "$path/assign"], ['PATCH', "$path/status"], ['PUT', "$path/tags"],
            ['POST', "$path/notes"], ['POST', "$path/ai-autoreply"], ['DELETE', $path],
            ['DELETE', "/api/app/messages/{$message->id}"], ['POST', "/api/app/messages/{$message->id}/react"],
            ['POST', '/api/app/conversations/start'],
        ] as [$method, $url]) {
            $this->json($method, $url)->assertForbidden();
        }
    }

    public function test_global_role_configuration_is_tenant_specific_and_can_be_cleared(): void
    {
        PlatformPermissionBootstrap::sync();
        [$owner] = $this->workspace('first');
        [$otherOwner] = $this->workspace('second');
        $role = Role::query()->whereNull('owner_id')->where('slug', 'agent')->firstOrFail();
        $member = fn (User $account) => User::create([
            'name' => 'Agent', 'email' => 'agent-'.$account->id.'@example.test', 'password' => 'some-test-password',
            'owner_id' => $account->id, 'role_id' => $role->id, 'is_active' => true,
        ]);
        $first = $member($owner);
        $second = $member($otherOwner);
        $this->actingAs($owner)->patchJson("/api/app/roles/{$role->id}", ['permission_ids' => []])->assertOk();

        PlatformPermissionBootstrap::sync();
        $this->assertSame([], $first->fresh()->allowedModules());
        $this->assertTrue($second->fresh()->hasPermission('inbox', 'send'));
    }

    public function test_assignee_picker_and_transfer_are_owner_only(): void
    {
        PlatformPermissionBootstrap::sync();
        [$owner] = $this->workspace('assign');
        $role = Role::query()->whereNull('owner_id')->where('slug', 'agent')->firstOrFail();
        $agent = User::create([
            'name' => 'Agent', 'email' => 'assignment-agent@example.test', 'password' => 'some-test-password',
            'owner_id' => $owner->id, 'role_id' => $role->id, 'is_active' => true,
        ]);
        [$conversation] = $this->thread($owner, $agent->id, 'Assigned contact');
        [$unassigned] = $this->thread($owner, null, 'Unassigned contact');
        $path = "/api/app/conversations/{$conversation->id}/assign";

        $this->assertTrue($agent->hasPermission('inbox', 'assign'));
        $this->actingAs($agent)->getJson('/api/app/agents?assignment_picker=1')->assertForbidden();
        $this->patchJson($path, ['assignee_id' => null])->assertForbidden();
        $this->getJson('/api/app/conversations')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/app/conversations/{$unassigned->id}/messages")->assertNotFound();
        $this->actingAs($owner)->getJson('/api/app/agents?assignment_picker=1')->assertOk();
        $this->patchJson($path, ['assignee_id' => null])->assertOk();
    }

    public function test_owner_role_catalog_reads_scoped_roles_without_writing(): void
    {
        PlatformPermissionBootstrap::sync();
        [$owner] = $this->workspace('roles');
        [$other] = $this->workspace('foreign-roles');
        $agent = Role::query()->whereNull('owner_id')->where('slug', 'agent')->firstOrFail();
        User::create([
            'name' => 'Member', 'email' => 'member-for-count@example.test', 'password' => 'some-test-password',
            'owner_id' => $other->id, 'role_id' => $agent->id, 'is_active' => true,
        ]);
        Role::create(['name' => 'Foreign role', 'slug' => 'foreign_role', 'module_access' => [], 'owner_id' => $other->id]);

        $connection = \Illuminate\Support\Facades\DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            $roles = $this->actingAs($owner)->getJson('/api/app/roles')->assertOk()
                ->assertJsonMissing(['name' => 'Foreign role'])->json('roles');
            $this->assertSame(1, collect($roles)->firstWhere('slug', 'owner')['users_count']);
            $this->assertSame(0, collect($roles)->firstWhere('slug', 'agent')['users_count']);
            $writes = collect($connection->getQueryLog())->filter(fn (array $entry) =>
                preg_match('/^\s*(insert|update|delete|replace)\b/i', $entry['query']));

            $this->assertCount(0, $writes);
        } finally {
            $connection->disableQueryLog();
        }
    }

    private function workspace(string $label): array
    {
        $owner = User::create([
            'name' => $label, 'email' => "$label@example.test", 'password' => 'some-test-password',
            'role_id' => Role::query()->whereNull('owner_id')->where('slug', 'owner')->value('id'),
            'is_active' => true,
        ]);
        $organization = Organization::create(['owner_user_id' => $owner->id, 'name' => $label]);

        return [$owner, $organization];
    }

    private function thread(User $owner, ?int $assignee, string $name): array
    {
        return AccountContext::runFor($owner->id, function () use ($name, $assignee): array {
            $contact = Contact::create(['name' => $name]);
            $conversation = Conversation::create(['contact_id' => $contact->id, 'assigned_agent_id' => $assignee]);
            $message = Message::create([
                'conversation_id' => $conversation->id, 'sender_type' => 'customer', 'content_text' => 'Visible message',
            ]);

            return [$conversation, $message];
        });
    }
}
