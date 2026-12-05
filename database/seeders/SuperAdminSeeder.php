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

            $email = strtolower(trim((string) env('SUPER_ADMIN_EMAIL')));
            $password = (string) env('SUPER_ADMIN_PASSWORD');
            $name = trim((string) env('SUPER_ADMIN_NAME', 'Super Admin')) ?: 'Super Admin';

            $localDefault = app()->environment(['local', 'testing']) && $email === '' && $password === '';
            if ($localDefault) {
                $email = 'super@gmail.com';
                $password = 'password';
            }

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

            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || (! $localDefault && $this->isWeakPassword($password))) {
                throw new \RuntimeException('Provide a valid Super Admin email and a strong password of at least 12 characters.');
            }

            User::create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'role_id' => $role->id,
                'owner_id' => null,
                'email_verified_at' => now(),
                'is_active' => true,
            ]);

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
