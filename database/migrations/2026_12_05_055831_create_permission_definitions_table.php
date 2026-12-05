<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('permission_definitions')) {
            return;
        }

        Schema::create('permission_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('module_key', 50);
            $table->string('action_key', 30);
            $table->string('label', 100);
            $table->string('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['module_key', 'action_key'], 'perm_defs_module_action_unique');
            $table->index(['module_key', 'is_active'], 'perm_defs_module_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_definitions');
    }
};
