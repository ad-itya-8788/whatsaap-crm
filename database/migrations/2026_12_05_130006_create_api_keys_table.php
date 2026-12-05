<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_keys', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('name', 100);
            $table->string('key_prefix', 24);
            $table->char('key_hash', 64);
            $table->json('scopes')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->boolean('is_active')->default(1);
            $table->unsignedBigInteger('owner_id');

            $table->unique('key_hash', 'api_keys_key_hash_unique');
            $table->index(['is_active', 'revoked_at'], 'api_keys_is_active_revoked_at_index');
            $table->index('owner_id', 'api_keys_owner_id_index');
            $table->index('created_by', 'api_keys_created_by_foreign');

            $table->foreign('created_by', 'api_keys_created_by_foreign')->references('id')->on('users')->onDelete('set null');
            $table->foreign('owner_id', 'api_keys_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_keys');
    }
};
