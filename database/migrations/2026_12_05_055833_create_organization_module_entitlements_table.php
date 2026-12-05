<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_module_entitlements')) {
            return;
        }

        Schema::create('organization_module_entitlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->unsignedBigInteger('permission_definition_id');
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('permission_definition_id', 'org_entitlement_permission_fk')
                ->references('id')->on('permission_definitions')->cascadeOnDelete();
            $table->unique(['organization_id', 'permission_definition_id'], 'org_entitlement_org_permission_unique');
            $table->index(['permission_definition_id', 'organization_id'], 'org_entitlement_permission_org_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_module_entitlements');
    }
};
