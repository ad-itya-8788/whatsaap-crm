<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_configs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->string('provider')->default('openai');
            $table->string('model')->default('gpt-4o-mini');
            $table->string('base_url')->nullable();
            $table->text('api_key');
            $table->text('embeddings_api_key')->nullable();
            $table->longText('system_prompt')->nullable();
            $table->boolean('is_active')->default(1);
            $table->boolean('auto_reply_enabled')->default(0);
            $table->unsignedInteger('auto_reply_max_per_conversation')->default(3);
            $table->unsignedBigInteger('handoff_agent_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique('owner_id', 'ai_configs_owner_unique');
            $table->index('handoff_agent_id', 'ai_configs_handoff_agent_id_foreign');
            $table->index('updated_by', 'ai_configs_updated_by_foreign');

            $table->foreign('handoff_agent_id', 'ai_configs_handoff_agent_id_foreign')->references('id')->on('users')->onDelete('set null');
            $table->foreign('owner_id', 'ai_configs_owner_id_foreign')->references('id')->on('users');
            $table->foreign('updated_by', 'ai_configs_updated_by_foreign')->references('id')->on('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_configs');
    }
};
