<?php

// Super Admin module tests: access control, cross-organization auditing, and the
// idempotent seeder. These run against the isolated local test database.

namespace Tests\Feature;

use App\Models\AuditLog;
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

    public function test_super_admin_can_open_read_only_pages(): void
    {
        $admin = $this->superAdmin();

        foreach ([
            '/super-admin',
            '/super-admin/organizations',
            '/super-admin/users',
            '/super-admin/whatsapp/accounts',
            '/super-admin/whatsapp/numbers',
            '/super-admin/quotas',
            '/super-admin/audit-logs',
            '/super-admin/settings',
        ] as $path) {
            $this->actingAs($admin)->get($path)->assertOk();
        }
    }

    public function test_viewing_an_organization_writes_an_audit_log(): void
    {
        $admin = $this->superAdmin();
        $owner = $this->owner();
        $organization = Organization::create([
            'owner_user_id' => $owner->id,
            'name' => 'Acme Workspace',
            'status' => Organization::STATUS_ACTIVE,
        ]);

        $this->actingAs($admin)
            ->get("/super-admin/organizations/{$organization->id}")
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $admin->id,
            'organization_id' => $organization->id,
            'action' => 'organization.view',
            'target_type' => 'organization',
        ]);

        $log = AuditLog::query()->where('action', 'organization.view')->firstOrFail();
        $this->assertSame($owner->id, (int) $log->metadata['owner_user_id']);
    }

    public function test_super_admin_seeder_is_idempotent_and_does_not_reset_password(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $this->seed(SuperAdminSeeder::class);

        $this->assertSame(1, User::query()->where('email', 'super@gmail.com')->count());

        $user = User::query()->where('email', 'super@gmail.com')->firstOrFail();
        $this->assertTrue($user->isSuperAdmin());

        $customHash = Hash::make('a-custom-password');
        $user->forceFill(['password' => $customHash])->save();

        $this->seed(SuperAdminSeeder::class);

        $this->assertSame($customHash, $user->fresh()->password);
    }
}
