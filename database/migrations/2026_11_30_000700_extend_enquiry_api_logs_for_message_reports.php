<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enquiry_api_logs', function (Blueprint $table) {
            $table->string('source', 20)->default('enquiry');
            $table->string('recipient_name')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->unsignedBigInteger('broadcast_recipient_id')->nullable()->unique();
            $table->timestamp('status_at')->nullable();
            $table->index(['created_at', 'id']);
            $table->index(['status', 'created_at']);
            $table->index(['application_name', 'created_at']);
            $table->index(['enquiry_type', 'created_at']);
            $table->index(['template_name', 'created_at']);
            $table->index('message_id');
        });

        DB::table('enquiry_api_logs')->whereNotNull('message_id')->select('id', 'message_id')
            ->chunkById(500, function ($logs): void {
                $messages = DB::table('messages')->whereIn('messages.id', $logs->pluck('message_id'))
                    ->leftJoin('conversations', 'conversations.id', '=', 'messages.conversation_id')
                    ->leftJoin('contacts', 'contacts.id', '=', 'conversations.contact_id')
                    ->get(['messages.id', 'contacts.name', 'messages.error_code', 'messages.provider_timestamp'])->keyBy('id');
                foreach ($logs as $log) {
                    if ($message = $messages->get($log->message_id)) {
                        DB::table('enquiry_api_logs')->where('id', $log->id)->update([
                            'recipient_name' => $message->name,
                            'error_code' => $message->error_code,
                            'status_at' => $message->provider_timestamp,
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('enquiry_api_logs', function (Blueprint $table) {
            $table->dropIndex(['created_at', 'id']);
            $table->dropIndex(['status', 'created_at']);
            $table->dropIndex(['application_name', 'created_at']);
            $table->dropIndex(['enquiry_type', 'created_at']);
            $table->dropIndex(['template_name', 'created_at']);
            $table->dropIndex(['message_id']);
            $table->dropUnique(['broadcast_recipient_id']);
            $table->dropColumn(['source', 'recipient_name', 'error_code', 'broadcast_recipient_id', 'status_at']);
        });
    }
};
