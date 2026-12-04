<?php

// Ye file contacts table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('phone')->nullable();
            $table->string('phone_normalized')->nullable();
            $table->string('wa_user_id')->nullable();
            $table->string('wa_username')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('company')->nullable();
            $table->string('avatar_url')->nullable();
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->index('created_at', 'contacts_created_at_index');
            $table->index('name', 'contacts_name_index');
            $table->unique(['owner_id', 'phone_normalized'], 'contacts_owner_phone_unique');
            $table->unique(['owner_id', 'wa_user_id'], 'contacts_owner_wa_user_unique');
            $table->index('phone', 'contacts_phone_index');
            $table->index(['updated_at', 'id'], 'contacts_updated_at_id_index');
            $table->index(['owner_id', 'updated_at', 'id'], 'crm_contacts_owner_updated');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
