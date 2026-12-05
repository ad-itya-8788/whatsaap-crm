<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_settings', function (Blueprint $table): void {
            $table->string('key');
            $table->json('value')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique(['owner_id', 'key'], 'crm_settings_owner_key_unique');

            $table->foreign('owner_id', 'crm_settings_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_settings');
    }
};
