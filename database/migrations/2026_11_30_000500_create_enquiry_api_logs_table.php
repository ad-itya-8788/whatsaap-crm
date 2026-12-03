<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enquiry_api_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id')->constrained()->cascadeOnDelete();
            $table->string('application_name', 100);
            $table->string('enquiry_id', 100);
            $table->string('enquiry_type', 100);
            $table->string('phone', 50);
            $table->string('template_name', 255)->nullable();
            $table->string('status', 32)->default('sending');
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('whatsapp_message_id', 255)->nullable();
            $table->text('error_reason')->nullable();
            $table->timestamps();

            $table->unique(['api_key_id', 'enquiry_id']);
            $table->index(['api_key_id', 'created_at']);
            $table->index('whatsapp_message_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_api_logs');
    }
};
