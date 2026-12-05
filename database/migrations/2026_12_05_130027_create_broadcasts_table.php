<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broadcasts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('template_id')->nullable();
            $table->string('name');
            $table->string('status')->default('draft');
            $table->dateTime('scheduled_at')->nullable();
            $table->json('audience');
            $table->json('personalization')->nullable();
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('delivered')->default(0);
            $table->unsignedInteger('read')->default(0);
            $table->unsignedInteger('replied')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->index('created_at', 'broadcasts_created_at_index');
            $table->index(['status', 'created_at'], 'broadcasts_status_created_at_index');
            $table->index(['status', 'scheduled_at'], 'broadcasts_status_scheduled_at_index');
            $table->index(['owner_id', 'created_at', 'id'], 'crm_broadcasts_owner_created');
            $table->index('template_id', 'broadcasts_template_id_foreign');
            $table->index('user_id', 'broadcasts_user_id_foreign');
            $table->index(['owner_id', 'status', 'created_at', 'id'], 'crm_broadcasts_owner_status_created');

            $table->foreign('owner_id', 'broadcasts_owner_id_foreign')->references('id')->on('users');
            $table->foreign('template_id', 'broadcasts_template_id_foreign')->references('id')->on('message_templates')->onDelete('set null');
            $table->foreign('user_id', 'broadcasts_user_id_foreign')->references('id')->on('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcasts');
    }
};
