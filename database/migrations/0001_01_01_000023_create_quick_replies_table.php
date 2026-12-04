<?php

// Ye file quick_replies table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quick_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('title');
            $table->text('body');
            $table->boolean('is_global')->default(false);
            $table->string('kind', 16)->default('text');
            $table->json('interactive_payload')->nullable();
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->index('owner_id', 'quick_replies_owner_id_index');
            $table->index('user_id', 'quick_replies_user_id_index');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quick_replies');
    }
};
