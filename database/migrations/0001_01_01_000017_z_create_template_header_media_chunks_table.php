<?php

// Ye file template_header_media_chunks table, columns aur constraints banana ke liye hai.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('template_header_media_chunks')) {
            return;
        }

        Schema::create('template_header_media_chunks', function (Blueprint $table) {
            $table->foreignId('message_template_id');
            $table->unsignedInteger('position');
            $table->mediumText('contents');
            $table->primary(['message_template_id', 'position']);
            $table->foreign('message_template_id')->references('id')->on('message_templates')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('migrations')->where('migration', '2026_11_30_000200_add_reusable_header_media_to_message_templates')->exists()) {
            return;
        }

        Schema::dropIfExists('template_header_media_chunks');
    }
};
