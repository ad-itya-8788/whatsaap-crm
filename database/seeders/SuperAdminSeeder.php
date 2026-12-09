<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        try {
            $role = Role::firstOrCreate(
                ['slug' => 'super_admin', 'owner_id' => null],
                [
                    'name' => 'Super Admin',
                    'module_access' => array_keys(Role::MODULES),
                    'owner_id' => null,
                ],
            );

            $email = strtolower(trim((string) config('app.super_admin.email')));
            $password = (string) config('app.super_admin.password');
            $name = trim((string) config('app.super_admin.name', 'Super Admin')) ?: 'Super Admin';

            if ($email === '' || $password === '') {
                $this->command?->warn('Set SUPER_ADMIN_EMAIL and SUPER_ADMIN_PASSWORD to bootstrap Super Admin.');

                return;
            }

            $existing = User::query()->where('email', $email)->first();
            if ($existing) {
                if ((int) $existing->role_id !== (int) $role->id || $existing->owner_id !== null) {
                    throw new \RuntimeException('Choose an email address that is not already registered.');
                }

                return;
            }

            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \RuntimeException("SUPER_ADMIN_EMAIL \"{$email}\" is not a valid email address.");
            }

            if ($this->isWeakPassword($password)) {
                throw new \RuntimeException('SUPER_ADMIN_PASSWORD is too weak: use at least 12 characters with an uppercase letter, a lowercase letter, a number and a symbol.');
            }

            $user = new User([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'role_id' => $role->id,
                'owner_id' => null,
                'is_active' => true,
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            $this->command?->info("Super Admin created: {$email}");
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function isWeakPassword(string $password): bool
    {
        return strlen($password) < 12
            || preg_match('/[a-z]/', $password) !== 1
            || preg_match('/[A-Z]/', $password) !== 1
            || preg_match('/\d/', $password) !== 1
            || preg_match('/[^A-Za-z0-9]/', $password) !== 1;
    }
}
