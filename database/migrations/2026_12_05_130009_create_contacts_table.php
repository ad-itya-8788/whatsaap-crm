<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table): void {
            $table->id();
            $table->string('phone')->nullable();
            $table->string('phone_normalized')->nullable();
            $table->string('wa_user_id')->nullable();
            $table->string('wa_username')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('company')->nullable();
            $table->string('avatar_url')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique(['owner_id', 'phone_normalized'], 'contacts_owner_phone_unique');
            $table->unique(['owner_id', 'wa_user_id'], 'contacts_owner_wa_user_unique');
            $table->index('created_at', 'contacts_created_at_index');
            $table->index('name', 'contacts_name_index');
            $table->index('phone', 'contacts_phone_index');
            $table->index(['updated_at', 'id'], 'contacts_updated_at_id_index');
            $table->index(['owner_id', 'updated_at', 'id'], 'crm_contacts_owner_updated');

            $table->foreign('owner_id', 'contacts_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
