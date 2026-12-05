<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enquiry_template_mappings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('api_key_id');
            $table->unsignedBigInteger('message_template_id');
            $table->unsignedBigInteger('whatsapp_config_id')->nullable();
            $table->string('enquiry_type', 100);
            $table->string('template_name');
            $table->string('template_language', 16)->default('en_US');
            $table->json('variable_map')->nullable();
            $table->boolean('is_active')->default(1);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique(['api_key_id', 'enquiry_type'], 'enquiry_template_mappings_api_key_id_enquiry_type_unique');
            $table->index(['api_key_id', 'is_active'], 'enquiry_template_mappings_api_key_id_is_active_index');
            $table->index('owner_id', 'enquiry_template_mappings_owner_id_index');
            $table->index('whatsapp_config_id', 'enquiry_template_mappings_whatsapp_config_id_foreign');
            $table->index('message_template_id', 'enquiry_template_mappings_message_template_id_foreign');

            $table->foreign('api_key_id', 'enquiry_template_mappings_api_key_id_foreign')->references('id')->on('api_keys')->onDelete('cascade');
            $table->foreign('message_template_id', 'enquiry_template_mappings_message_template_id_foreign')->references('id')->on('message_templates')->onDelete('cascade');
            $table->foreign('owner_id', 'enquiry_template_mappings_owner_id_foreign')->references('id')->on('users');
            $table->foreign('whatsapp_config_id', 'enquiry_template_mappings_whatsapp_config_id_foreign')->references('id')->on('whatsapp_configs')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_template_mappings');
    }
};
