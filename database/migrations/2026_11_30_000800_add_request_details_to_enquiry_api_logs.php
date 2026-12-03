<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('enquiry_api_logs')) {
            return;
        }

        Schema::table('enquiry_api_logs', function (Blueprint $table): void {
            if (! Schema::hasColumn('enquiry_api_logs', 'source')) {
                $table->string('source', 20)->default('enquiry');
            }
            if (! Schema::hasColumn('enquiry_api_logs', 'recipient_name')) {
                $table->string('recipient_name')->nullable();
            }
            if (! Schema::hasColumn('enquiry_api_logs', 'error_code')) {
                $table->string('error_code', 64)->nullable();
            }
            if (! Schema::hasColumn('enquiry_api_logs', 'broadcast_recipient_id')) {
                $table->unsignedBigInteger('broadcast_recipient_id')->nullable()->unique();
            }
            if (! Schema::hasColumn('enquiry_api_logs', 'status_at')) {
                $table->timestamp('status_at')->nullable();
            }
            if (! Schema::hasColumn('enquiry_api_logs', 'request_method')) {
                $table->string('request_method', 16)->nullable();
            }
            if (! Schema::hasColumn('enquiry_api_logs', 'request_endpoint')) {
                $table->string('request_endpoint', 255)->nullable();
            }
            if (! Schema::hasColumn('enquiry_api_logs', 'http_status')) {
                $table->unsignedSmallInteger('http_status')->nullable();
            }
        });

        DB::table('enquiry_api_logs')->whereNull('request_method')->update(['request_method' => 'POST']);

        if (Schema::hasColumn('enquiry_api_logs', 'source')) {
            $endpoints = [
                'enquiry' => '/api/v1/enquiries',
                'message' => '/api/v1/messages',
                'broadcast' => '/api/v1/broadcasts',
            ];
            foreach ($endpoints as $source => $endpoint) {
                DB::table('enquiry_api_logs')->where('source', $source)
                    ->whereNull('request_endpoint')->update(['request_endpoint' => $endpoint]);
            }
        }

        DB::table('enquiry_api_logs')->whereNull('request_endpoint')
            ->update(['request_endpoint' => '/api/v1/enquiries']);
    }

    public function down(): void
    {
        if (! Schema::hasTable('enquiry_api_logs')) {
            return;
        }

        Schema::table('enquiry_api_logs', function (Blueprint $table): void {
            foreach (['request_method', 'request_endpoint', 'http_status'] as $column) {
                if (Schema::hasColumn('enquiry_api_logs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        $reportsMigrationApplied = DB::table('migrations')
            ->where('migration', '2026_11_30_000700_extend_enquiry_api_logs_for_message_reports')
            ->exists();

        if ($reportsMigrationApplied) {
            return;
        }

        Schema::table('enquiry_api_logs', function (Blueprint $table): void {
            if (Schema::hasColumn('enquiry_api_logs', 'source')) {
                $table->dropColumn('source');
            }
            if (Schema::hasColumn('enquiry_api_logs', 'recipient_name')) {
                $table->dropColumn('recipient_name');
            }
            if (Schema::hasColumn('enquiry_api_logs', 'error_code')) {
                $table->dropColumn('error_code');
            }
            if (Schema::hasColumn('enquiry_api_logs', 'broadcast_recipient_id')) {
                $table->dropUnique(['broadcast_recipient_id']);
                $table->dropColumn('broadcast_recipient_id');
            }
            if (Schema::hasColumn('enquiry_api_logs', 'status_at')) {
                $table->dropColumn('status_at');
            }
        });
    }
};
