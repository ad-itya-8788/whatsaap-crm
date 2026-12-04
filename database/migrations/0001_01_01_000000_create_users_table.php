<?php

// Ye file users table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('avatar_url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('presence_status', 8)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->foreignId('role_id');
            $table->foreignId('owner_id')->nullable();
            $table->index(['is_active', 'last_seen_at'], 'users_active_last_seen_index');
            $table->unique('email', 'users_email_unique');
            $table->index('owner_id', 'users_owner_id_index');
            $table->foreign('owner_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('role_id')->references('id')->on('roles')->restrictOnDelete();
        });

        // Roles must exist before users, and workspace-owned roles reference users.
        Schema::table('roles', function (Blueprint $table) {
            $table->foreign('owner_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->dropForeign(['owner_id']));
        Schema::dropIfExists('users');
    }
};
