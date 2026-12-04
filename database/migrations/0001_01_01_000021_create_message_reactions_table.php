<?php

// Ye file message_reactions table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id');
            $table->string('actor_type', 16);
            $table->unsignedBigInteger('actor_id');
            $table->string('emoji', 32);
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->unique(['message_id', 'actor_type', 'actor_id'], 'message_reactions_actor_unique');
            $table->index('owner_id', 'message_reactions_owner_id_index');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('message_id')->references('id')->on('messages')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_reactions');
    }
};
