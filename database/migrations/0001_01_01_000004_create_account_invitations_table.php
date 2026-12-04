<?php

// Ye file account_invitations table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_invitations', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64);
            $table->string('role');
            $table->string('label', 80)->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('accepted_by')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->dateTime('expires_at');
            $table->timestamps();
            $table->foreignId('owner_id');
            $table->index(['accepted_at', 'expires_at'], 'account_invitations_accepted_at_expires_at_index');
            $table->index('owner_id', 'account_invitations_owner_id_index');
            $table->unique('token_hash', 'account_invitations_token_hash_unique');
            $table->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('accepted_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_invitations');
    }
};
