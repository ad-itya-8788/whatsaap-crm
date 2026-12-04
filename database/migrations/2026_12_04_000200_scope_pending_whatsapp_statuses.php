<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pending_message_statuses', function (Blueprint $table): void {
            $table->string('phone_number_id', 32)->default('');
        });

        Schema::table('pending_message_statuses', function (Blueprint $table): void {
            $table->unique(['owner_id', 'phone_number_id', 'wamid', 'status'], 'pending_status_connection_unique');
            $table->dropUnique('pending_message_statuses_wamid_status_unique_owner');
        });
    }

    public function down(): void
    {
        Schema::table('pending_message_statuses', function (Blueprint $table): void {
            $table->unique(['owner_id', 'wamid', 'status'], 'pending_message_statuses_wamid_status_unique_owner');
            $table->dropUnique('pending_status_connection_unique');
        });
        Schema::table('pending_message_statuses', fn (Blueprint $table) => $table->dropColumn('phone_number_id'));
    }
};
