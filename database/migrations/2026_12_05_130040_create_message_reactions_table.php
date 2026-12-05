<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_reactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('message_id');
            $table->string('actor_type', 16);
            $table->unsignedBigInteger('actor_id');
            $table->string('emoji', 32);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique(['message_id', 'actor_type', 'actor_id'], 'message_reactions_actor_unique');
            $table->index('owner_id', 'message_reactions_owner_id_index');

            $table->foreign('message_id', 'message_reactions_message_id_foreign')->references('id')->on('messages')->onDelete('cascade');
            $table->foreign('owner_id', 'message_reactions_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_reactions');
    }
};
