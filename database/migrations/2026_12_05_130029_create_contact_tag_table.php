<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_tag', function (Blueprint $table): void {
            $table->unsignedBigInteger('contact_id');
            $table->unsignedBigInteger('tag_id');

            $table->primary(['contact_id', 'tag_id']);
            $table->index('tag_id', 'contact_tag_tag_id_foreign');

            $table->foreign('contact_id', 'contact_tag_contact_id_foreign')->references('id')->on('contacts')->onDelete('cascade');
            $table->foreign('tag_id', 'contact_tag_tag_id_foreign')->references('id')->on('tags')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_tag');
    }
};
