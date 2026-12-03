<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('contact_custom_values');
        Schema::dropIfExists('custom_fields');
    }

    public function down(): void
    {
        Schema::create('custom_fields', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('label');
            $table->string('type');
            $table->json('options')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('required')->default(false);
            $table->timestamps();
            $table->index(['is_active', 'label'], 'custom_fields_active_label_index');
        });

        Schema::create('contact_custom_values', function (Blueprint $table) {
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('custom_field_id')->constrained('custom_fields')->cascadeOnDelete();
            $table->text('value')->nullable();
            $table->unique(['contact_id', 'custom_field_id']);
        });
    }
};
