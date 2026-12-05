<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_invitations', function (Blueprint $table): void {
            $table->id();
            $table->char('token_hash', 64);
            $table->string('role');
            $table->string('label', 80)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('accepted_by')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->dateTime('expires_at');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique('token_hash', 'account_invitations_token_hash_unique');
            $table->index(['accepted_at', 'expires_at'], 'account_invitations_accepted_at_expires_at_index');
            $table->index('owner_id', 'account_invitations_owner_id_index');
            $table->index('created_by', 'account_invitations_created_by_foreign');
            $table->index('accepted_by', 'account_invitations_accepted_by_foreign');

            $table->foreign('accepted_by', 'account_invitations_accepted_by_foreign')->references('id')->on('users')->onDelete('set null');
            $table->foreign('created_by', 'account_invitations_created_by_foreign')->references('id')->on('users')->onDelete('set null');
            $table->foreign('owner_id', 'account_invitations_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_invitations');
    }
};
