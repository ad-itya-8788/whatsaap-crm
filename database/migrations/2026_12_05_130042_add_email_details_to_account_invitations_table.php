<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_invitations', function (Blueprint $table): void {
            $table->string('invitee_name', 120)->nullable()->after('label');
            $table->string('email')->nullable()->after('invitee_name');
        });
    }

    public function down(): void
    {
        Schema::table('account_invitations', function (Blueprint $table): void {
            $table->dropColumn(['invitee_name', 'email']);
        });
    }
};
