<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Roles reference their owning user, and users reference a role.
        // MySQL permits the forward reference during table creation with FK checks off.
        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::create('roles', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('description')->nullable();
                $table->string('slug');
                $table->json('module_access');
                $table->boolean('is_active')->default(1);
                $table->boolean('is_system')->default(0);
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unsignedBigInteger('owner_id')->nullable();

                $table->unique('slug', 'roles_slug_unique');
                $table->index('owner_id', 'roles_owner_id_index');
                $table->index(['owner_id', 'is_active', 'name'], 'crm_roles_owner_active_name');

                $table->foreign('owner_id', 'roles_owner_id_foreign')->references('id')->on('users')->onDelete('set null');
            });
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('roles');
    }
};
