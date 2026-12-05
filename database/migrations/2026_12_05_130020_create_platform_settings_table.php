<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table): void {
            $table->string('key', 64);
            $table->string('value', 120);

            $table->primary('key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
