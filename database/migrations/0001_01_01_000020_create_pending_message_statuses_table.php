<?php

// Ye file pending_message_statuses table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pending_message_statuses', function (Blueprint $table) {
            $table->id();
            $table->string('wamid');
            $table->string('status');
            $table->integer('error_code')->nullable();
            $table->string('error_title')->nullable();
            $table->text('error_details')->nullable();
            $table->timestamp('status_at')->nullable();
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->string('phone_number_id', 32)->default('');
            $table->index('created_at', 'pending_message_statuses_created_at_index');
            $table->unique(['owner_id', 'phone_number_id', 'wamid', 'status'], 'pending_status_connection_unique');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_message_statuses');
    }
};
