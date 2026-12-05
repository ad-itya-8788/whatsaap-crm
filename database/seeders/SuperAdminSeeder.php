<?php

// Ye seeder platform Super Admin role aur ek Super Admin user idempotently banata hai.
// Local default: super@gmail.com / password. Production mein credentials env se aate hain
// aur weak password refuse kiya jata hai. Maujooda user ka password kabhi reset nahi hota.

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class SuperAdminSeeder extends Seeder
{
    private const LOCAL_EMAIL = 'super@gmail.com';

    private const LOCAL_PASSWORD = 'password';

    public function run(): void
    {
        try {
            $role = Role::firstOrCreate(
                ['slug' => 'super_admin'],
                [
                    'name' => 'Super Admin',
                    'module_access' => array_keys(Role::MODULES),
                    'owner_id' => null,
                ],
            );

            $isProduction = app()->environment('production');

            if ($isProduction) {
                $email = trim((string) env('SUPER_ADMIN_EMAIL', ''));
                $password = (string) env('SUPER_ADMIN_PASSWORD', '');
                $name = trim((string) env('SUPER_ADMIN_NAME', 'Super Admin'));

                if ($email === '' || $password === '') {
                    $this->command?->warn(
                        'Skipping Super Admin seed: set SUPER_ADMIN_EMAIL and SUPER_ADMIN_PASSWORD in production.',
                    );

                    return;
                }

                if ($this->isWeakPassword($password)) {
                    throw new \RuntimeException(
                        'SUPER_ADMIN_PASSWORD is too weak. Use at least 12 characters with upper/lowercase letters, a number, and a symbol.',
                    );
                }
            } else {
                $email = trim((string) env('SUPER_ADMIN_EMAIL', self::LOCAL_EMAIL)) ?: self::LOCAL_EMAIL;
                $password = (string) env('SUPER_ADMIN_PASSWORD', self::LOCAL_PASSWORD) ?: self::LOCAL_PASSWORD;
                $name = trim((string) env('SUPER_ADMIN_NAME', 'Super Admin')) ?: 'Super Admin';
            }

            $existing = User::query()->where('email', $email)->first();

            if ($existing) {
                // Never reset an existing password; only ensure platform role/state is correct.
                $existing->forceFill([
                    'role_id' => $role->id,
                    'is_active' => true,
                ])->save();

                $this->command?->info("Super Admin already exists: {$email}");

                return;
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
