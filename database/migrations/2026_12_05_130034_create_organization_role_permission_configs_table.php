<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_role_permission_configs', function (Blueprint $table): void {
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('role_id');

            $table->primary(['organization_id', 'role_id']);
            $table->index('role_id', 'organization_role_permission_configs_role_id_foreign');

            $table->foreign('organization_id', 'organization_role_permission_configs_organization_id_foreign')->references('id')->on('organizations')->onDelete('cascade');
            $table->foreign('role_id', 'organization_role_permission_configs_role_id_foreign')->references('id')->on('roles')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_role_permission_configs');
    }
};
