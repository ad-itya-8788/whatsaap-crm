<?php

// Ye file database seeding ka main entry point ke liye hai.

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        try {
            $this->call(AdityaOwnerSeeder::class);
            $this->call(SuperAdminSeeder::class);
            $this->call(PermissionCatalogSeeder::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
