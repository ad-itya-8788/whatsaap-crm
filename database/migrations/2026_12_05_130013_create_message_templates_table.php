<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('category')->default('Marketing');
            $table->string('language')->default('en_US');
            $table->string('header_type')->nullable();
            $table->text('header_content')->nullable();
            $table->text('header_media_url')->nullable();
            $table->string('header_preview_path')->nullable();
            $table->text('header_handle')->nullable();
            $table->text('body_text')->nullable();
            $table->text('footer_text')->nullable();
            $table->json('buttons')->nullable();
            $table->json('sample_values')->nullable();
            $table->string('status')->default('DRAFT');
            $table->string('meta_template_id')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('quality_score')->nullable();
            $table->text('submission_error')->nullable();
            $table->timestamp('last_submitted_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->string('header_media_type')->nullable();
            $table->string('header_media_filename')->nullable();
            $table->string('header_media_mime')->nullable();
            $table->char('header_media_version', 36)->nullable();
            $table->unsignedBigInteger('owner_id');

            $table->unique(['owner_id', 'name', 'language'], 'message_templates_owner_name_language_unique');
            $table->index(['owner_id', 'updated_at', 'id'], 'crm_templates_owner_updated');
            $table->index('meta_template_id', 'message_templates_meta_template_id_index');
            $table->index(['status', 'name'], 'message_templates_status_name_index');
            $table->index(['owner_id', 'status', 'name'], 'crm_templates_owner_status_name');

            $table->foreign('owner_id', 'message_templates_owner_id_foreign')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_templates');
    }
};
