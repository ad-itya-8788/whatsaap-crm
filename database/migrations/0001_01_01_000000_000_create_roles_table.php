<?php

// Ye file roles table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A previously installed schema already contains the built-in roles.
        if (Schema::hasTable('roles')) {
            return;
        }

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->json('module_access');
            $table->timestamps();
            $table->foreignId('owner_id')->nullable();
            $table->index('owner_id', 'roles_owner_id_index');
            $table->unique('slug', 'roles_slug_unique');
        });

        $now = now();
        DB::table('roles')->insert([
            ['name' => 'Owner', 'slug' => 'owner', 'module_access' => '[]', 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Agent', 'slug' => 'agent', 'module_access' => '["inbox","contacts","notifications"]', 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Viewer', 'slug' => 'viewer', 'module_access' => '["dashboard","reports"]', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        if (DB::table('migrations')->where('migration', '2026_11_27_000100_create_module_roles')->exists()) {
            return;
        }

        Schema::dropIfExists('roles');
    }
};
