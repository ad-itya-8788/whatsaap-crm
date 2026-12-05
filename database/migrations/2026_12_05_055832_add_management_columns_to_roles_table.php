<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            if (! Schema::hasColumn('roles', 'description')) {
                $table->string('description', 255)->nullable()->after('name');
            }
            if (! Schema::hasColumn('roles', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('module_access');
            }
            if (! Schema::hasColumn('roles', 'is_system')) {
                $table->boolean('is_system')->default(false)->after('is_active');
            }
        });

        DB::table('roles')
            ->whereNull('owner_id')
            ->whereIn('slug', ['owner', 'super_admin', 'agent', 'viewer'])
            ->update(['is_system' => true, 'is_active' => true]);

        DB::table('roles')->whereNull('owner_id')->where('slug', 'owner')
            ->update(['description' => 'Organization owner with access to granted workspace modules.']);
        DB::table('roles')->whereNull('owner_id')->where('slug', 'super_admin')
            ->update(['description' => 'Platform administrator with full Super Admin console access.']);

        // Product rule: no internal quota system. Drop column when supported.
        if (Schema::hasColumn('organizations', 'message_quota')) {
            try {
                Schema::table('organizations', function (Blueprint $table) {
                    $table->dropColumn('message_quota');
                });
            } catch (\Throwable $e) {
                // SQLite/legacy DB may not support dropping; leave unused column inert.
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('organizations', 'message_quota')) {
            try {
                Schema::table('organizations', function (Blueprint $table) {
                    $table->unsignedBigInteger('message_quota')->nullable();
                });
            } catch (\Throwable $e) {
                // ignore
            }
        }

        Schema::table('roles', function (Blueprint $table) {
            foreach (['description', 'is_active', 'is_system'] as $col) {
                if (Schema::hasColumn('roles', $col)) {
                    try { $table->dropColumn($col); } catch (\Throwable $e) { /* sqlite */ }
                }
            }
        });
    }
};
