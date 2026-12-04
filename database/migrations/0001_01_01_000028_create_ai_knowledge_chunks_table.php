<?php

// Ye file ai_knowledge_chunks table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_knowledge_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id');
            $table->unsignedInteger('chunk_index');
            $table->text('content');
            $table->longText('embedding')->nullable();
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->unique(['document_id', 'chunk_index'], 'ai_knowledge_chunks_document_index_unique');
            $table->index('owner_id', 'ai_knowledge_chunks_owner_id_index');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('document_id')->references('id')->on('ai_knowledge_documents')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_knowledge_chunks');
    }
};
