<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_role_permissions')) {
            return;
        }

        Schema::create('organization_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->unsignedBigInteger('permission_definition_id');
            $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('permission_definition_id', 'org_role_perm_permission_fk')
                ->references('id')->on('permission_definitions')->cascadeOnDelete();
            $table->unique(['organization_id', 'role_id', 'permission_definition_id'], 'org_role_permission_unique');
            $table->index(['role_id', 'organization_id'], 'org_role_permission_role_org_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_role_permissions');
    }
};
