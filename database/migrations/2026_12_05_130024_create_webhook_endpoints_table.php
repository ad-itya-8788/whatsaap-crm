<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('url');
            $table->text('secret');
            $table->json('events');
            $table->boolean('is_active')->default(1);
            $table->timestamp('last_delivery_at')->nullable();
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->index('owner_id', 'webhook_endpoints_owner_id_index');
            $table->index('created_by', 'webhook_endpoints_created_by_foreign');

            $table->foreign('created_by', 'webhook_endpoints_created_by_foreign')->references('id')->on('users')->onDelete('set null');
            $table->foreign('owner_id', 'webhook_endpoints_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_endpoints');
    }
};
