<?php

// Ye file enquiry_template_mappings table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enquiry_template_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id');
            $table->foreignId('message_template_id');
            $table->foreignId('whatsapp_config_id')->nullable();
            $table->string('enquiry_type', 100);
            $table->string('template_name', 255);
            $table->string('template_language', 16)->default('en_US');
            $table->json('variable_map')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->unique(['api_key_id', 'enquiry_type'], 'enquiry_template_mappings_api_key_id_enquiry_type_unique');
            $table->index(['api_key_id', 'is_active'], 'enquiry_template_mappings_api_key_id_is_active_index');
            $table->index('owner_id', 'enquiry_template_mappings_owner_id_index');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('whatsapp_config_id')->references('id')->on('whatsapp_configs')->nullOnDelete();
            $table->foreign('message_template_id')->references('id')->on('message_templates')->cascadeOnDelete();
            $table->foreign('api_key_id')->references('id')->on('api_keys')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_template_mappings');
    }
};
