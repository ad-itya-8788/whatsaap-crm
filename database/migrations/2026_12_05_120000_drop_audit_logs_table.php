<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Permanently deletes all existing platform audit records.
        Schema::dropIfExists('audit_logs');
    }

    public function down(): void
    {
        (require __DIR__.'/2026_12_05_000002_create_audit_logs_table.php')->up();
    }
};
