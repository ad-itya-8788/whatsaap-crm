<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_role_permissions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('permission_definition_id');
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['organization_id', 'role_id', 'permission_definition_id'], 'org_role_permission_unique');
            $table->index('assigned_by_user_id', 'organization_role_permissions_assigned_by_user_id_foreign');
            $table->index('permission_definition_id', 'org_role_perm_permission_fk');
            $table->index(['role_id', 'organization_id'], 'org_role_permission_role_org_idx');

            $table->foreign('permission_definition_id', 'org_role_perm_permission_fk')->references('id')->on('permission_definitions')->onDelete('cascade');
            $table->foreign('assigned_by_user_id', 'organization_role_permissions_assigned_by_user_id_foreign')->references('id')->on('users')->onDelete('set null');
            $table->foreign('organization_id', 'organization_role_permissions_organization_id_foreign')->references('id')->on('organizations')->onDelete('cascade');
            $table->foreign('role_id', 'organization_role_permissions_role_id_foreign')->references('id')->on('roles')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_role_permissions');
    }
};
