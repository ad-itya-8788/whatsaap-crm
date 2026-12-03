<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enquiry_template_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_template_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_config_id')->nullable()->constrained()->nullOnDelete();
            $table->string('enquiry_type', 100);
            $table->string('template_name', 255);
            $table->string('template_language', 16)->default('en_US');
            $table->json('variable_map')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['api_key_id', 'enquiry_type']);
            $table->index(['api_key_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_template_mappings');
    }
};
