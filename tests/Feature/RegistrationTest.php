<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase;

class RegistrationTest extends TestCase
{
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
    }

    public function test_a_new_business_owner_can_register_and_is_signed_in(): void
    {
        $agentRole = Role::query()->where('slug', 'agent')->firstOrFail();

        $response = $this->withHeader('Origin', 'http://localhost')->postJson('/api/register', [
            'name' => '  New Owner  ',
            'email' => 'New.Owner@Example.com',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
            'owner_id' => 999,
            'role_id' => $agentRole->id,
        ]);

        $response->assertCreated()
            ->assertJsonPath('user.name', 'New Owner')
            ->assertJsonPath('user.email', 'new.owner@example.com')
            ->assertJsonPath('user.role', 'owner')
            ->assertJsonPath('user.is_owner', true);

        $user = User::query()->where('email', 'new.owner@example.com')->firstOrFail();

        $this->assertNull($user->owner_id);
        $this->assertSame('owner', $user->assignedRole?->slug);
        $this->assertSame($user->id, $response->json('user.account_owner_id'));
        $this->assertSame(array_keys(Role::MODULES), $response->json('user.module_access'));
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_registration_rejects_an_existing_email(): void
    {
        $ownerRole = Role::query()->where('slug', 'owner')->firstOrFail();

        User::create([
            'name' => 'Existing Owner',
            'email' => 'existing@example.com',
            'password' => 'StrongPass123!',
            'role_id' => $ownerRole->id,
        ]);

        $this->withHeader('Origin', 'http://localhost')
            ->postJson('/api/register', [
                'name' => 'Another Owner',
                'email' => 'existing@example.com',
                'password' => 'StrongPass123!',
                'password_confirmation' => 'StrongPass123!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertSame(1, User::query()->where('email', 'existing@example.com')->count());
    }
}
