<?php

// Ye file crm_settings table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_settings', function (Blueprint $table) {
            $table->string('key');
            $table->json('value')->nullable();
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->unique(['owner_id', 'key'], 'crm_settings_owner_key_unique');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_settings');
    }
};
