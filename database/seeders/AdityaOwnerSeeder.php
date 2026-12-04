<?php

// Ye file configured owner account setup ke liye hai.

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdityaOwnerSeeder extends Seeder
{
    public function run(): void
    {
        try {
            $ownerRole = Role::query()->where('slug', 'owner')->firstOrFail();

            User::updateOrCreate(
                ['email' => 'aditya@gmail.com'],
                [
                    'name' => 'Aditya',
                    'password' => Hash::make('password'),
                    'role_id' => $ownerRole->id,
                    'email_verified_at' => now(),
                    'is_active' => true,
                ],
            );
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
