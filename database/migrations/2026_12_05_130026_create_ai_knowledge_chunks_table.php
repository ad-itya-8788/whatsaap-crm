<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_knowledge_chunks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('document_id');
            $table->unsignedInteger('chunk_index');
            $table->text('content');
            $table->longText('embedding')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique(['document_id', 'chunk_index'], 'ai_knowledge_chunks_document_index_unique');
            $table->index('owner_id', 'ai_knowledge_chunks_owner_id_index');

            $table->foreign('document_id', 'ai_knowledge_chunks_document_id_foreign')->references('id')->on('ai_knowledge_documents')->onDelete('cascade');
            $table->foreign('owner_id', 'ai_knowledge_chunks_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_knowledge_chunks');
    }
};
