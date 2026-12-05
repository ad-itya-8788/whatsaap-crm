<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_module_entitlements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('permission_definition_id');
            $table->unsignedBigInteger('granted_by_user_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['organization_id', 'permission_definition_id'], 'org_entitlement_org_permission_unique');
            $table->index('granted_by_user_id', 'organization_module_entitlements_granted_by_user_id_foreign');
            $table->index(['permission_definition_id', 'organization_id'], 'org_entitlement_permission_org_idx');

            $table->foreign('permission_definition_id', 'org_entitlement_permission_fk')->references('id')->on('permission_definitions')->onDelete('cascade');
            $table->foreign('granted_by_user_id', 'organization_module_entitlements_granted_by_user_id_foreign')->references('id')->on('users')->onDelete('set null');
            $table->foreign('organization_id', 'organization_module_entitlements_organization_id_foreign')->references('id')->on('organizations')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_module_entitlements');
    }
};
