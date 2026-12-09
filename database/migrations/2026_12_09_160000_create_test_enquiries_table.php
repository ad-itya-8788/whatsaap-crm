<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_enquiries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('api_key_id');
            $table->string('enquiry_id', 100);
            $table->string('name');
            $table->string('phone', 16);
            $table->string('email')->nullable();
            $table->string('enquiry_type', 100);
            $table->string('branch')->nullable();
            $table->string('course')->nullable();
            $table->json('form_data');
            $table->string('template_name')->nullable();
            $table->string('template_language', 16)->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('status', 24);
            $table->string('error_message', 500)->nullable();
            $table->timestamp('consent_at');
            $table->timestamps();

            $table->unique(['owner_id', 'enquiry_id']);
            $table->index(['owner_id', 'id']);
            $table->index(['owner_id', 'enquiry_type', 'id']);
            $table->index(['owner_id', 'phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('test_enquiries');
    }
};
