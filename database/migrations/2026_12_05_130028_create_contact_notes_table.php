<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_notes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('contact_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->text('body');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->index(['contact_id', 'created_at'], 'contact_notes_contact_id_created_at_index');
            $table->index('owner_id', 'contact_notes_owner_id_index');
            $table->index('user_id', 'contact_notes_user_id_foreign');

            $table->foreign('contact_id', 'contact_notes_contact_id_foreign')->references('id')->on('contacts')->onDelete('cascade');
            $table->foreign('owner_id', 'contact_notes_owner_id_foreign')->references('id')->on('users');
            $table->foreign('user_id', 'contact_notes_user_id_foreign')->references('id')->on('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_notes');
    }
};
