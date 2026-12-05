<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quick_replies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('title');
            $table->text('body');
            $table->boolean('is_global')->default(0);
            $table->string('kind', 16)->default('text');
            $table->json('interactive_payload')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->index('owner_id', 'quick_replies_owner_id_index');
            $table->index('user_id', 'quick_replies_user_id_index');
            $table->index(['owner_id', 'title'], 'crm_quick_replies_owner_title');

            $table->foreign('owner_id', 'quick_replies_owner_id_foreign')->references('id')->on('users');
            $table->foreign('user_id', 'quick_replies_user_id_foreign')->references('id')->on('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quick_replies');
    }
};
