<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->index(['owner_id', 'created_at', 'id'], 'crm_contacts_owner_created');
        });
        Schema::create('organization_report_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('requested_by')->index();
            $table->date('date_from');
            $table->date('date_to');
            $table->string('format', 8);
            $table->string('status', 16);
            $table->unsignedBigInteger('rows_total')->default(0);
            $table->unsignedBigInteger('rows_written')->default(0);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_report_exports');
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex('crm_contacts_owner_created');
        });
    }
};
