<?php

// Ye file broadcasts table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broadcasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('template_id')->nullable();
            $table->string('name');
            $table->string('status')->default('draft');
            $table->dateTime('scheduled_at')->nullable();
            $table->json('audience');
            $table->json('personalization')->nullable();
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('delivered')->default(0);
            $table->unsignedInteger('read')->default(0);
            $table->unsignedInteger('replied')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->index('created_at', 'broadcasts_created_at_index');
            $table->index(['status', 'created_at'], 'broadcasts_status_created_at_index');
            $table->index(['status', 'scheduled_at'], 'broadcasts_status_scheduled_at_index');
            $table->index(['owner_id', 'created_at', 'id'], 'crm_broadcasts_owner_created');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('template_id')->references('id')->on('message_templates')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcasts');
    }
};
