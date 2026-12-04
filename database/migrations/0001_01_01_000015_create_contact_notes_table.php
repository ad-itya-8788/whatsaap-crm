<?php

// Ye file contact_notes table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id');
            $table->foreignId('user_id')->nullable();
            $table->text('body');
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->index(['contact_id', 'created_at'], 'contact_notes_contact_id_created_at_index');
            $table->index('owner_id', 'contact_notes_owner_id_index');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('contact_id')->references('id')->on('contacts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_notes');
    }
};
