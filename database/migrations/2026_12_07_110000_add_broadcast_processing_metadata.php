<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table): void {
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('last_error')->nullable();
        });

        Schema::table('broadcast_recipients', function (Blueprint $table): void {
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestamp('processing_at')->nullable();
            $table->index(
                ['broadcast_id', 'status', 'updated_at'],
                'broadcast_recipients_broadcast_status_updated_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('broadcast_recipients', function (Blueprint $table): void {
            $table->dropIndex('broadcast_recipients_broadcast_status_updated_index');
            $table->dropColumn(['attempt_count', 'processing_at']);
        });

        Schema::table('broadcasts', function (Blueprint $table): void {
            $table->dropColumn(['started_at', 'completed_at', 'last_error']);
        });
    }
};
