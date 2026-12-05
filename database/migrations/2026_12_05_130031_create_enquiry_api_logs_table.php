<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enquiry_api_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('api_key_id');
            $table->string('application_name', 100);
            $table->string('enquiry_id', 100);
            $table->string('enquiry_type', 100);
            $table->string('phone', 50);
            $table->string('template_name')->nullable();
            $table->string('status', 32)->default('sending');
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('whatsapp_message_id')->nullable();
            $table->text('error_reason')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->string('source', 20)->default('enquiry');
            $table->string('recipient_name')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->unsignedBigInteger('broadcast_recipient_id')->nullable();
            $table->timestamp('status_at')->nullable();
            $table->string('request_method', 16)->nullable();
            $table->string('request_endpoint')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique(['api_key_id', 'enquiry_id'], 'enquiry_api_logs_api_key_id_enquiry_id_unique');
            $table->unique('broadcast_recipient_id', 'enquiry_api_logs_broadcast_recipient_id_unique');
            $table->index(['api_key_id', 'created_at'], 'enquiry_api_logs_api_key_id_created_at_index');
            $table->index(['api_key_id', 'id'], 'enquiry_api_logs_api_key_id_id_index');
            $table->index(['application_name', 'created_at'], 'enquiry_api_logs_application_name_created_at_index');
            $table->index(['created_at', 'id'], 'enquiry_api_logs_created_at_id_index');
            $table->index(['enquiry_type', 'created_at'], 'enquiry_api_logs_enquiry_type_created_at_index');
            $table->index('message_id', 'enquiry_api_logs_message_id_index');
            $table->index('owner_id', 'enquiry_api_logs_owner_id_index');
            $table->index(['status', 'created_at'], 'enquiry_api_logs_status_created_at_index');
            $table->index(['template_name', 'created_at'], 'enquiry_api_logs_template_name_created_at_index');
            $table->index('whatsapp_message_id', 'enquiry_api_logs_whatsapp_message_id_index');
            $table->index(['owner_id', 'created_at', 'id'], 'crm_enquiry_logs_owner_created');
            $table->index(['owner_id', 'status', 'created_at', 'id'], 'crm_enquiry_logs_owner_status_created');

            $table->foreign('api_key_id', 'enquiry_api_logs_api_key_id_foreign')->references('id')->on('api_keys')->onDelete('cascade');
            $table->foreign('owner_id', 'enquiry_api_logs_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_api_logs');
    }
};
