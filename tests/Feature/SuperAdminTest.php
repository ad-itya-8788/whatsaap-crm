<?php

// Super Admin module tests: access control, and the
// idempotent seeder. These run against the isolated local test database.

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SuperAdminTest extends TestCase
{
    use RefreshDatabase;

    private function role(string $slug, string $name): Role
    {
        return Role::firstOrCreate(
            ['owner_id' => null, 'slug' => $slug],
            ['name' => $name, 'module_access' => array_keys(Role::MODULES)],
        );
    }

    private function superAdmin(): User
    {
        return User::create([
            'name' => 'Platform Admin',
            'email' => 'platform-admin@example.test',
            'password' => 'secret-password',
            'role_id' => $this->role('super_admin', 'Super Admin')->id,
            'is_active' => true,
        ]);
    }

    private function owner(): User
    {
        return User::create([
            'name' => 'Workspace Owner',
            'email' => 'workspace-owner@example.test',
            'password' => 'secret-password',
            'role_id' => $this->role('owner', 'Owner')->id,
            'is_active' => true,
        ]);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/super-admin')->assertRedirect('/login');
    }

    public function test_regular_owner_cannot_open_super_admin_routes(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)
            ->get('/super-admin')
            ->assertForbidden();

        $this->actingAs($owner)
            ->get('/super-admin/organizations')
            ->assertForbidden();
    }

    public function test_super_admin_can_open_platform_pages(): void
    {
        $admin = $this->superAdmin();

        foreach ([
            '/super-admin',
            '/super-admin/organizations',
            '/super-admin/users',
            '/super-admin/whatsapp/accounts',
            '/super-admin/whatsapp/numbers',
            '/super-admin/roles',
            '/super-admin/users/create',
            '/super-admin/organizations/create',
            '/super-admin/settings',
        ] as $path) {
            $this->actingAs($admin)->get($path)->assertOk();
        }
    }

    public function test_super_admin_tables_load_after_the_page_shell(): void
    {
        $this->withoutVite();
        config(['inertia.testing.ensure_pages_exist' => false]);
        $admin = $this->superAdmin();
        $owner = $this->owner();
        $organization = Organization::create(['owner_user_id' => $owner->id, 'name' => 'Workspace']);
        $this->actingAs($admin);

        foreach ([
            '/super-admin/users' => 'users',
            '/super-admin/roles' => 'roles',
            '/super-admin/settings' => 'platform',
            '/super-admin/whatsapp/accounts' => 'listing',
            "/super-admin/organizations/{$organization->id}" => 'details',
            "/super-admin/organizations/{$organization->id}/directory/templates" => 'records',
        ] as $path => $prop) {
            $this->get($path)->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->missing($prop)
                ->loadDeferredProps(fn (\Inertia\Testing\AssertableInertia $loaded) => $loaded->has($prop)));
        }
    }

    public function test_tag_management_is_scoped_to_the_selected_organization(): void
    {
        $admin = $this->superAdmin();
        $owner = $this->owner();
        $organization = Organization::create(['owner_user_id' => $owner->id, 'name' => 'First workspace']);
        $other = $owner->replicate()->fill(['email' => 'other-owner@example.test']);
        $other->save();
        $otherOrganization = Organization::create(['owner_user_id' => $other->id, 'name' => 'Second workspace']);
        $path = "/super-admin/organizations/{$organization->id}/directory/tags";
        $otherPath = "/super-admin/organizations/{$otherOrganization->id}/directory/tags";

        $this->actingAs($owner)->post($path, ['name' => 'Customers'])->assertForbidden();
        $this->actingAs($admin)->get($path)->assertOk();
        $this->post($path, ['name' => 'Customers', 'color' => '#336699'])->assertSessionHasNoErrors();
        $tag = \App\Models\Tag::forOwner($owner->id)->where('name', 'Customers')->firstOrFail();
        $this->put("$otherPath/{$tag->id}", ['name' => 'Changed'])->assertNotFound();
        $this->delete("$otherPath/{$tag->id}")->assertNotFound();
        $this->put("$path/{$tag->id}", ['name' => 'Leads'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('tags', ['id' => $tag->id, 'name' => 'Leads']);
        $this->delete("$path/{$tag->id}")->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('tags', ['id' => $tag->id]);
    }

    public function test_super_admin_can_manage_contacts_and_knowledge_in_an_organization(): void
    {
        $admin = $this->superAdmin();
        $owner = $this->owner();
        $organization = Organization::create(['owner_user_id' => $owner->id, 'name' => 'Workspace']);
        $directory = "/super-admin/organizations/{$organization->id}/directory";

        $this->actingAs($admin)->post("$directory/contacts", ['name' => 'Customer', 'phone' => '+14155552671'])
            ->assertSessionHasNoErrors();
        $contact = \App\Models\Contact::forOwner($owner->id)->where('name', 'Customer')->firstOrFail();
        $this->put("$directory/contacts/{$contact->id}", ['name' => 'Updated', 'phone' => $contact->phone])
            ->assertSessionHasNoErrors();
        $this->assertSame('Updated', $contact->fresh()->name);
        $this->delete("$directory/contacts/{$contact->id}")->assertSessionHasNoErrors();

        $this->post("$directory/knowledge", ['title' => 'Return policy', 'content' => 'Contact support.', 'is_active' => true])
            ->assertSessionHasNoErrors();
        $document = \App\Models\AiKnowledgeDocument::forOwner($owner->id)->firstOrFail();
        $this->put("$directory/knowledge/{$document->id}", ['title' => 'Returns', 'content' => 'Use the help desk.', 'is_active' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse($document->fresh()->is_active);
        $this->delete("$directory/knowledge/{$document->id}")->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('ai_knowledge_documents', ['id' => $document->id]);
    }

    public function test_super_admin_can_suspend_and_reactivate_an_organization(): void
    {
        $admin = $this->superAdmin();
        $owner = $this->owner();
        $organization = Organization::create(['owner_user_id' => $owner->id, 'name' => 'Workspace']);
        $path = "/super-admin/organizations/{$organization->id}";

        $this->actingAs($admin)->put($path, ['name' => 'Renamed', 'status' => 'suspended'])->assertSessionHasNoErrors();
        $this->assertFalse($owner->fresh()->is_active);
        $this->assertSame('suspended', $organization->fresh()->status);
        $this->put($path, ['name' => 'Renamed', 'status' => 'active'])->assertSessionHasNoErrors();
        $this->assertTrue($owner->fresh()->is_active);
        $this->assertSame('Renamed', $organization->fresh()->name);
    }

    public function test_super_admin_can_manage_local_campaign_drafts(): void
    {
        $admin = $this->superAdmin();
        $owner = $this->owner();
        $organization = Organization::create(['owner_user_id' => $owner->id, 'name' => 'Workspace']);
        $directory = "/super-admin/organizations/{$organization->id}/directory";
        $template = ['name' => 'test_draft', 'category' => 'UTILITY', 'language' => 'en_US', 'body_text' => 'Hello'];
        $this->actingAs($admin)->post("$directory/templates", $template)->assertSessionHasNoErrors();
        $draft = \App\Models\MessageTemplate::forOwner($owner->id)->firstOrFail();
        $this->post("$directory/broadcasts", ['name' => 'Campaign', 'template_id' => $draft->id])->assertSessionHasNoErrors();
        $broadcast = \App\Models\Broadcast::forOwner($owner->id)->firstOrFail();
        $this->assertSame('draft', $broadcast->status);
        $this->delete("$directory/templates/{$draft->id}")->assertSessionHasErrors('record');
        $broadcast->update(['status' => 'sending']);
        $this->delete("$directory/broadcasts/{$broadcast->id}")->assertSessionHasErrors('record');
        $broadcast->update(['status' => 'draft']);
        $this->delete("$directory/broadcasts/{$broadcast->id}")->assertSessionHasNoErrors();
        $this->delete("$directory/templates/{$draft->id}")->assertSessionHasNoErrors();
    }

    public function test_platform_display_name_can_only_be_changed_by_super_admin(): void
    {
        $path = '/super-admin/settings';
        $this->actingAs($this->owner())->put($path, ['display_name' => 'New name'])->assertForbidden();
        $this->actingAs($this->superAdmin())->put($path, ['display_name' => 'New name'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('platform_settings', ['key' => 'display_name', 'value' => 'New name']);
    }

    public function test_super_admin_seeder_is_idempotent_and_does_not_reset_password(): void
    {
        putenv('SUPER_ADMIN_EMAIL=admin@example.test');
        putenv('SUPER_ADMIN_PASSWORD=Secure-Testing-345!');
        try {
            $this->assertBootstrapIsIdempotent();
        } finally {
            putenv('SUPER_ADMIN_EMAIL');
            putenv('SUPER_ADMIN_PASSWORD');
        }
    }

    private function assertBootstrapIsIdempotent(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $this->seed(SuperAdminSeeder::class);

        $this->assertSame(1, User::query()->where('email', 'admin@example.test')->count());

        $user = User::query()->where('email', 'admin@example.test')->firstOrFail();
        $this->assertTrue($user->isSuperAdmin());

        $customHash = Hash::make('a-custom-password');
        $user->forceFill(['password' => $customHash])->save();

        $this->seed(SuperAdminSeeder::class);

        $this->assertSame($customHash, $user->fresh()->password);
    }
}
