<?php

// Ye file enquiry_api_logs table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enquiry_api_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id');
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
            $table->string('source', 20)->default('enquiry');
            $table->string('recipient_name')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->unsignedBigInteger('broadcast_recipient_id')->nullable();
            $table->timestamp('status_at')->nullable();
            $table->string('request_method', 16)->nullable();
            $table->string('request_endpoint', 255)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->foreignId('owner_id');
            $table->index(['api_key_id', 'created_at'], 'enquiry_api_logs_api_key_id_created_at_index');
            $table->unique(['api_key_id', 'enquiry_id'], 'enquiry_api_logs_api_key_id_enquiry_id_unique');
            $table->index(['api_key_id', 'id'], 'enquiry_api_logs_api_key_id_id_index');
            $table->index(['application_name', 'created_at'], 'enquiry_api_logs_application_name_created_at_index');
            $table->unique('broadcast_recipient_id', 'enquiry_api_logs_broadcast_recipient_id_unique');
            $table->index(['created_at', 'id'], 'enquiry_api_logs_created_at_id_index');
            $table->index(['enquiry_type', 'created_at'], 'enquiry_api_logs_enquiry_type_created_at_index');
            $table->index('message_id', 'enquiry_api_logs_message_id_index');
            $table->index('owner_id', 'enquiry_api_logs_owner_id_index');
            $table->index(['status', 'created_at'], 'enquiry_api_logs_status_created_at_index');
            $table->index(['template_name', 'created_at'], 'enquiry_api_logs_template_name_created_at_index');
            $table->index('whatsapp_message_id', 'enquiry_api_logs_whatsapp_message_id_index');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('api_key_id')->references('id')->on('api_keys')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_api_logs');
    }
};
