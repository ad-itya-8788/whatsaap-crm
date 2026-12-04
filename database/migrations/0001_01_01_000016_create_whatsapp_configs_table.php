<?php

// Ye file whatsapp_configs table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('phone_number_id');
            $table->string('waba_id')->nullable();
            $table->text('access_token');
            $table->text('verify_token')->nullable();
            $table->string('status')->default('disconnected');
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('subscribed_apps_at')->nullable();
            $table->text('last_registration_error')->nullable();
            $table->boolean('mirror_inbound_media')->default(true);
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->unique('owner_id', 'whatsapp_configs_owner_unique');
            $table->unique('phone_number_id', 'whatsapp_configs_phone_number_unique');
            $table->index(['waba_id', 'status'], 'crm_whatsapp_waba_status');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_configs');
    }
};
