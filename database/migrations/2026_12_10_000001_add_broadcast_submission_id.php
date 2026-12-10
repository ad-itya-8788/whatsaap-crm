<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table): void {
            $table->string('submission_id', 36)->nullable();
            $table->unique(['owner_id', 'user_id', 'submission_id'], 'broadcasts_submission_unique');
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $table): void {
            $table->dropUnique('broadcasts_submission_unique');
            $table->dropColumn('submission_id');
        });
    }
};
