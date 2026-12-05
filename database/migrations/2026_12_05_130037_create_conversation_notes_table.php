<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_notes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('user_id');
            $table->text('body');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->index(['conversation_id', 'created_at'], 'conversation_notes_conversation_id_created_at_index');
            $table->index('owner_id', 'conversation_notes_owner_id_index');
            $table->index('user_id', 'conversation_notes_user_id_foreign');

            $table->foreign('conversation_id', 'conversation_notes_conversation_id_foreign')->references('id')->on('conversations')->onDelete('cascade');
            $table->foreign('owner_id', 'conversation_notes_owner_id_foreign')->references('id')->on('users');
            $table->foreign('user_id', 'conversation_notes_user_id_foreign')->references('id')->on('users')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_notes');
    }
};
