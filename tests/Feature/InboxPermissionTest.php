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

    public function test_inbox_view_loads_assigned_threads_and_blocks_mutations(): void
    {
        PlatformPermissionBootstrap::sync();
        [$owner, $organization] = $this->workspace('first');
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
        [$foreign] = $this->thread($otherOwner, null, 'Foreign contact');

        $this->actingAs($viewer)->get('/inbox')->assertOk();
        $this->getJson('/api/user')->assertOk()->assertJsonPath('user.permissions.inbox', ['view']);
        $this->getJson('/api/app/conversations')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $assigned->id)->assertJsonPath('data.0.contact.name', 'Assigned contact');
        $path = "/api/app/conversations/{$assigned->id}";
        $this->getJson($path)->assertOk();
        $this->getJson("$path/messages")->assertOk()->assertJsonFragment(['content_text' => 'Visible message']);
        $this->getJson("$path/notes")->assertOk();
        foreach ([$unassigned, $foreign] as $invisible) {
            $this->getJson("/api/app/conversations/{$invisible->id}")->assertNotFound();
            $this->getJson("/api/app/conversations/{$invisible->id}/messages")->assertNotFound();
        }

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
        $path = "/api/app/conversations/{$conversation->id}/assign";

        $this->assertTrue($agent->hasPermission('inbox', 'assign'));
        $this->actingAs($agent)->getJson('/api/app/agents?assignment_picker=1')->assertForbidden();
        $this->patchJson($path, ['assignee_id' => null])->assertForbidden();
        $this->actingAs($owner)->getJson('/api/app/agents?assignment_picker=1')->assertOk();
        $this->patchJson($path, ['assignee_id' => null])->assertOk();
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
