<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('avatar_url')->nullable();
            $table->boolean('is_active')->default(1);
            $table->string('presence_status', 8)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('owner_id')->nullable();

            $table->unique('email', 'users_email_unique');
            $table->index(['is_active', 'last_seen_at'], 'users_active_last_seen_index');
            $table->index('owner_id', 'users_owner_id_index');
            $table->index('role_id', 'users_role_id_foreign');
            $table->index(['owner_id', 'role_id', 'id'], 'crm_users_owner_role_id');

            $table->foreign('owner_id', 'users_owner_id_foreign')->references('id')->on('users')->onDelete('set null');
            $table->foreign('role_id', 'users_role_id_foreign')->references('id')->on('roles');
        });
    }

    public function down(): void
    {
        // The roles table is rolled back immediately after users.
        Schema::withoutForeignKeyConstraints(fn () => Schema::dropIfExists('users'));
    }
};
