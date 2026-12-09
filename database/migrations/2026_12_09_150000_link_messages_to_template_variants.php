<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->foreignId('message_template_id')->nullable()->constrained('message_templates')->nullOnDelete();
        });

        // Historical messages only stored the name. Link those with one possible variant.
        $variants = DB::table('message_templates')->select('owner_id', 'name')
            ->selectRaw('MIN(id) as template_id')->groupBy('owner_id', 'name')->havingRaw('COUNT(*) = 1');
        DB::table('messages')->joinSub($variants, 'variant', function ($join): void {
            $join->on('variant.owner_id', '=', 'messages.owner_id')->on('variant.name', '=', 'messages.template_name');
        })->whereNull('messages.message_template_id')->where('messages.content_type', 'template')
            ->select('messages.id', 'variant.template_id')->chunkById(500, function ($rows): void {
                foreach ($rows->groupBy('template_id') as $templateId => $messages) {
                    DB::table('messages')->whereNull('message_template_id')->whereIn('id', $messages->pluck('id'))
                        ->update(['message_template_id' => $templateId]);
                }
            }, 'messages.id', 'id');
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropConstrainedForeignId('message_template_id'));
    }
};
