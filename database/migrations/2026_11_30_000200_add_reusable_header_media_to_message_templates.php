<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_templates', function (Blueprint $table) {
            $table->text('header_media_url')->nullable()->change();
            $table->string('header_media_type')->nullable();
            $table->string('header_media_filename')->nullable();
            $table->string('header_media_mime')->nullable();
            $table->uuid('header_media_version')->nullable();
        });

        Schema::create('template_header_media_chunks', function (Blueprint $table) {
            $table->foreignId('message_template_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->mediumText('contents');
            $table->primary(['message_template_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('template_header_media_chunks');

        Schema::table('message_templates', function (Blueprint $table) {
            // Keep the wider URL column so rolling back does not truncate saved URLs.
            $table->dropColumn(['header_media_type', 'header_media_filename', 'header_media_mime', 'header_media_version']);
        });
    }
};
