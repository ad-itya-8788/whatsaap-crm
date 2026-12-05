<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('mode');
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->boolean('success')->default(1);
            $table->text('error')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->index(['created_at', 'mode'], 'ai_usage_logs_created_at_mode_index');
            $table->index('owner_id', 'ai_usage_logs_owner_id_index');
            $table->index('conversation_id', 'ai_usage_logs_conversation_id_foreign');
            $table->index('user_id', 'ai_usage_logs_user_id_foreign');

            $table->foreign('conversation_id', 'ai_usage_logs_conversation_id_foreign')->references('id')->on('conversations')->onDelete('set null');
            $table->foreign('owner_id', 'ai_usage_logs_owner_id_foreign')->references('id')->on('users');
            $table->foreign('user_id', 'ai_usage_logs_user_id_foreign')->references('id')->on('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_logs');
    }
};
