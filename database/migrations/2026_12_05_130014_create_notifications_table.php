<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('type', 64);
            $table->string('title');
            $table->text('body')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->index(['owner_id', 'user_id', 'id'], 'crm_notifications_owner_user_cursor');
            $table->index('created_at', 'notifications_created_at_index');
            $table->index(['user_id', 'created_at'], 'notifications_user_created_at_index');
            $table->index(['user_id', 'id'], 'notifications_user_id_id_index');
            $table->index(['user_id', 'read_at'], 'notifications_user_id_read_at_index');
            $table->index(['owner_id', 'user_id', 'created_at', 'id'], 'crm_notifications_owner_user_created');

            $table->foreign('owner_id', 'notifications_owner_id_foreign')->references('id')->on('users');
            $table->foreign('user_id', 'notifications_user_id_foreign')->references('id')->on('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
