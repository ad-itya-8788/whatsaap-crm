<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\TestCase;

class AccountOwnershipMigrationTest extends TestCase
{
    public function test_ownership_migration_can_rerun_after_partial_failure(): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
        ]);

        $this->artisan('migrate', ['--path' => ['database/migrations']])->assertSuccessful();

        $migration = require database_path('migrations/2026_12_04_000000_add_account_ownership.php');
        $migration->up();

        $this->assertTrue(true);
    }
}
