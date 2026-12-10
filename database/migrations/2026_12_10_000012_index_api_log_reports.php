<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enquiry_api_logs', function (Blueprint $table): void {
            $table->index(['owner_id', 'created_at', 'id'], 'enquiry_workspace_created');
            $table->index(['owner_id', 'source', 'created_at', 'id'], 'enquiry_workspace_source_created');
        });
    }

    public function down(): void
    {
        Schema::table('enquiry_api_logs', function (Blueprint $table): void {
            $table->dropIndex('enquiry_workspace_created');
            $table->dropIndex('enquiry_workspace_source_created');
        });
    }
};
