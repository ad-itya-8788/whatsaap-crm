<?php

namespace Database\Seeders;

use App\Services\PlatformPermissionBootstrap;
use Illuminate\Database\Seeder;

class PermissionCatalogSeeder extends Seeder
{
    public function run(): void
    {
        PlatformPermissionBootstrap::sync();
    }
}
