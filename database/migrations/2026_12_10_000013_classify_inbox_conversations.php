<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->unsignedTinyInteger('inbox_kind')->default(0);
            $table->timestamp('inbox_promoted_at')->nullable();
        });
        DB::table('conversations')->select('id')->chunkById(500, function ($rows): void {
            DB::table('conversations')->whereIn('id', $rows->pluck('id'))->where('inbox_kind', 0)->update([
                'inbox_kind' => DB::raw("CASE
                    WHEN last_inbound_at IS NOT NULL OR EXISTS (SELECT 1 FROM messages
                        WHERE messages.conversation_id = conversations.id AND messages.owner_id = conversations.owner_id
                        AND (sender_type = 'customer' OR content_type <> 'template')) THEN 1
                    WHEN EXISTS (SELECT 1 FROM messages WHERE messages.conversation_id = conversations.id
                        AND messages.owner_id = conversations.owner_id AND content_type = 'template') THEN 2
                    ELSE 0 END"),
            ]);
        });
        DB::table('conversations')->where('inbox_kind', 2)->whereNull('last_message_at')
            ->update(['last_message_at' => DB::raw('COALESCE(updated_at, created_at, CURRENT_TIMESTAMP)')]);

        Schema::table('conversations', fn (Blueprint $table) =>
            $table->index(['owner_id', 'inbox_kind', 'last_message_at', 'id'], 'conversations_owner_inbox_recent'));
        Schema::table('messages', fn (Blueprint $table) =>
            $table->index(['owner_id', 'content_type', 'id'], 'messages_owner_content_cursor'));
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropIndex('messages_owner_content_cursor'));
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropIndex('conversations_owner_inbox_recent');
            $table->dropColumn(['inbox_kind', 'inbox_promoted_at']);
        });
    }
};
