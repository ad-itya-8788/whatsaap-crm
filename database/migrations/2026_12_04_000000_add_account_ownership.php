<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const OWNED_TABLES = [
        'whatsapp_configs',
        'contacts',
        'tags',
        'contact_notes',
        'message_templates',
        'conversations',
        'messages',
        'pending_message_statuses',
        'message_reactions',
        'conversation_notes',
        'quick_replies',
        'broadcasts',
        'broadcast_recipients',
        'ai_configs',
        'ai_knowledge_documents',
        'ai_knowledge_chunks',
        'ai_usage_logs',
        'notifications',
        'api_keys',
        'webhook_endpoints',
        'enquiry_template_mappings',
        'enquiry_api_logs',
    ];

    public function up(): void
    {
        $this->addOwnerColumn('users');
        $this->addOwnerColumn('roles');
        $this->addOwnerColumn('account_invitations');

        foreach (self::OWNED_TABLES as $table) {
            $this->addOwnerColumn($table);
        }

        $this->addOwnerColumn('crm_settings', 'key');

        $legacyOwnerId = $this->legacyOwnerId();

        if ($legacyOwnerId !== null) {
            $this->backfillLegacyOwner($legacyOwnerId);
        }

        $this->assertNoAmbiguousOwnership();

        foreach (self::OWNED_TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'owner_id')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unsignedBigInteger('owner_id')->nullable(false)->change());
            }
        }

        if (Schema::hasTable('account_invitations') && Schema::hasColumn('account_invitations', 'owner_id')) {
            Schema::table('account_invitations', fn (Blueprint $blueprint) => $blueprint->unsignedBigInteger('owner_id')->nullable(false)->change());
        }

        if (Schema::hasTable('crm_settings') && Schema::hasColumn('crm_settings', 'owner_id')) {
            Schema::table('crm_settings', fn (Blueprint $blueprint) => $blueprint->unsignedBigInteger('owner_id')->nullable(false)->change());
        }

        $this->addOwnerForeignKeys();
        $this->replaceGlobalUniquesWithAccountUniques();
        $this->addAccountIndexes();
    }

    public function down(): void
    {
        $this->dropAccountUniques();

        foreach (['users', 'roles', 'account_invitations', 'crm_settings', ...self::OWNED_TABLES] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'owner_id')) {
                continue;
            }

            foreach (Schema::getForeignKeys($table) as $foreign) {
                if ($foreign['columns'] === ['owner_id']) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign($foreign['name']));
                }
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                if (Schema::hasColumn($table, 'owner_id')) {
                    $blueprint->dropColumn('owner_id');
                }
            });
        }
    }

    private function addOwnerColumn(string $table, ?string $after = 'id'): void
    {
        if (! Schema::hasTable($table) || Schema::hasColumn($table, 'owner_id')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($after): void {
            $column = $blueprint->unsignedBigInteger('owner_id')->nullable();
            if ($after !== null && Schema::hasColumn($blueprint->getTable(), $after)) {
                $column->after($after);
            }
        });
    }

    private function legacyOwnerId(): ?int
    {
        $configured = config('account.legacy_owner_id');
        if ($configured !== null && $configured !== '') {
            $ownerId = (int) $configured;
            $ownerRoleId = DB::table('roles')->where('slug', 'owner')->value('id');
            if (! DB::table('users')->where('id', $ownerId)->where('is_active', true)->where('role_id', $ownerRoleId)->exists()) {
                throw new RuntimeException("LEGACY_OWNER_ID={$ownerId} is not an active business owner.");
            }

            return $ownerId;
        }

        $ownerRoleId = DB::table('roles')->where('slug', 'owner')->value('id');
        $owners = $ownerRoleId ? DB::table('users')->where('role_id', $ownerRoleId)->pluck('id') : collect();

        if ($owners->count() === 1) {
            return (int) $owners->first();
        }

        if (! $this->hasLegacyAccountData()) {
            return null;
        }

        throw new RuntimeException(
            'Multiple or missing owner accounts were found. Set LEGACY_OWNER_ID to the confirmed legacy owner user ID before running this migration.'
        );
    }

    private function hasLegacyAccountData(): bool
    {
        foreach (['users', 'account_invitations', 'whatsapp_configs', 'contacts', 'tags', 'message_templates', 'conversations', 'messages', 'broadcasts', 'api_keys', 'crm_settings'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function backfillLegacyOwner(int $ownerId): void
    {
        $ownerRoleId = DB::table('roles')->where('slug', 'owner')->value('id');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'owner_id')) {
            DB::table('users')->whereNotNull('role_id')->where('role_id', '!=', $ownerRoleId)->update(['owner_id' => $ownerId]);
            DB::table('users')->where('role_id', $ownerRoleId)->update(['owner_id' => null]);
        }

        if (Schema::hasTable('roles') && Schema::hasColumn('roles', 'owner_id')) {
            DB::table('roles')->whereNotIn('slug', ['owner', 'agent', 'viewer'])->update(['owner_id' => $ownerId]);
        }

        foreach (['account_invitations', 'crm_settings', ...self::OWNED_TABLES] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'owner_id')) {
                DB::table($table)->whereNull('owner_id')->update(['owner_id' => $ownerId]);
            }
        }

        if (Schema::hasTable('ai_knowledge_chunks') && Schema::hasTable('ai_knowledge_documents')) {
            DB::table('ai_knowledge_chunks')->orderBy('id')->chunkById(500, function ($chunks): void {
                $owners = DB::table('ai_knowledge_documents')
                    ->whereIn('id', $chunks->pluck('document_id')->unique())
                    ->pluck('owner_id', 'id');

                foreach ($chunks as $chunk) {
                    if (isset($owners[$chunk->document_id])) {
                        DB::table('ai_knowledge_chunks')->where('id', $chunk->id)->update(['owner_id' => $owners[$chunk->document_id]]);
                    }
                }
            });
        }

        if (Schema::hasTable('enquiry_template_mappings') && Schema::hasTable('api_keys')) {
            DB::table('enquiry_template_mappings')->orderBy('id')->chunkById(500, function ($mappings): void {
                $owners = DB::table('api_keys')->whereIn('id', $mappings->pluck('api_key_id')->unique())->pluck('owner_id', 'id');
                foreach ($mappings as $mapping) {
                    if (isset($owners[$mapping->api_key_id])) {
                        DB::table('enquiry_template_mappings')->where('id', $mapping->id)->update(['owner_id' => $owners[$mapping->api_key_id]]);
                    }
                }
            });
        }

        if (Schema::hasTable('enquiry_api_logs') && Schema::hasTable('api_keys')) {
            DB::table('enquiry_api_logs')->orderBy('id')->chunkById(500, function ($logs): void {
                $owners = DB::table('api_keys')->whereIn('id', $logs->pluck('api_key_id')->unique())->pluck('owner_id', 'id');
                foreach ($logs as $log) {
                    if (isset($owners[$log->api_key_id])) {
                        DB::table('enquiry_api_logs')->where('id', $log->id)->update(['owner_id' => $owners[$log->api_key_id]]);
                    }
                }
            });
        }
    }

    private function assertNoAmbiguousOwnership(): void
    {
        $this->assertNoDuplicate('whatsapp_configs', ['phone_number_id'], 'phone_number_id');
        $this->assertNoDuplicate('whatsapp_configs', ['owner_id'], 'one WhatsApp config per owner');
        $this->assertNoDuplicate('ai_configs', ['owner_id'], 'one AI config per owner');
        $this->assertNoDuplicate('contacts', ['owner_id', 'phone_normalized'], 'owner/contact phone');
        $this->assertNoDuplicate('contacts', ['owner_id', 'wa_user_id'], 'owner/WhatsApp user ID');
        $this->assertNoDuplicate('tags', ['owner_id', 'name'], 'owner/tag name');
        $this->assertNoDuplicate('message_templates', ['owner_id', 'name', 'language'], 'owner/template name/language');
        $this->assertNoDuplicate('conversations', ['owner_id', 'contact_id'], 'owner/contact conversation');
        $this->assertNoDuplicate('crm_settings', ['owner_id', 'key'], 'owner/setting key');
    }

    private function assertNoDuplicate(string $table, array $columns, string $label): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return;
            }
        }

        $duplicates = DB::table($table)
            ->select($columns)
            ->whereNotNull($columns[0])
            ->groupBy($columns)
            ->havingRaw('COUNT(*) > 1')
            ->limit(5)
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                "Ambiguous {$label} rows exist in {$table}. Review these rows before enforcing account ownership: ".$duplicates->toJson()
            );
        }
    }

    private function addOwnerForeignKeys(): void
    {
        foreach (['users', 'roles'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'owner_id') && ! $this->hasOwnerForeignKey($table)) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->foreign('owner_id')->references('id')->on('users')->nullOnDelete();
                });
            }
        }

        foreach (['account_invitations', 'crm_settings', ...self::OWNED_TABLES] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'owner_id') && ! $this->hasOwnerForeignKey($table)) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->foreign('owner_id')->references('id')->on('users')->restrictOnDelete();
                });
            }
        }
    }

    private function replaceGlobalUniquesWithAccountUniques(): void
    {
        $this->dropIndexIfExists('contacts', 'contacts_phone_normalized_unique');
        $this->dropIndexIfExists('contacts', 'contacts_wa_user_id_unique');
        $this->addUniqueIfMissing('contacts', ['owner_id', 'phone_normalized'], 'contacts_owner_phone_unique');
        $this->addUniqueIfMissing('contacts', ['owner_id', 'wa_user_id'], 'contacts_owner_wa_user_unique');

        $this->dropIndexIfExists('tags', 'tags_name_unique');
        $this->addUniqueIfMissing('tags', ['owner_id', 'name'], 'tags_owner_name_unique');

        $this->dropIndexIfExists('message_templates', 'message_templates_name_language_unique');
        $this->addUniqueIfMissing('message_templates', ['owner_id', 'name', 'language'], 'message_templates_owner_name_language_unique');

        $this->dropIndexIfExists('conversations', 'conversations_contact_id_unique');
        $this->addUniqueIfMissing('conversations', ['owner_id', 'contact_id'], 'conversations_owner_contact_unique');

        $this->addUniqueIfMissing('whatsapp_configs', ['phone_number_id'], 'whatsapp_configs_phone_number_unique');
        $this->addUniqueIfMissing('whatsapp_configs', ['owner_id'], 'whatsapp_configs_owner_unique');
        $this->addUniqueIfMissing('ai_configs', ['owner_id'], 'ai_configs_owner_unique');

        if (Schema::hasTable('crm_settings') && $this->hasPrimaryKey('crm_settings')) {
            Schema::table('crm_settings', fn (Blueprint $blueprint) => $blueprint->dropPrimary());
        }
        $this->addUniqueIfMissing('crm_settings', ['owner_id', 'key'], 'crm_settings_owner_key_unique');

        $this->addUniqueIfMissing('ai_knowledge_chunks', ['document_id', 'chunk_index'], 'ai_knowledge_chunks_document_index_unique');
    }

    private function hasOwnerForeignKey(string $table): bool
    {
        return collect(Schema::getForeignKeys($table))
            ->contains(fn (array $foreign): bool => $foreign['columns'] === ['owner_id']);
    }

    private function hasPrimaryKey(string $table): bool
    {
        return collect(Schema::getIndexes($table))
            ->contains(fn (array $index): bool => (bool) ($index['primary'] ?? false) || ($index['name'] ?? null) === 'PRIMARY');
    }

    private function dropIndexIfExists(string $table, string $name): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $index = collect(Schema::getIndexes($table))->firstWhere('name', $name);
        if (! $index) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($index): void {
            if ($index['primary'] ?? false) {
                $blueprint->dropPrimary();
            } else {
                $blueprint->dropIndex($index['name']);
            }
        });
    }

    private function addUniqueIfMissing(string $table, array $columns, string $name): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return;
            }
        }

        $exists = collect(Schema::getIndexes($table))->contains(fn (array $index): bool => $index['name'] === $name);
        if (! $exists) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($columns, $name));
        }
    }

    private function addAccountIndexes(): void
    {
        $tables = [
            'users', 'roles', 'account_invitations', 'crm_settings', ...self::OWNED_TABLES,
        ];

        foreach ($tables as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'owner_id')) {
                continue;
            }

            $hasIndex = collect(Schema::getIndexes($table))->contains(function (array $index): bool {
                return $index['columns'] === ['owner_id'];
            });

            if (! $hasIndex) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index('owner_id'));
            }
        }
    }

    private function dropAccountUniques(): void
    {
        $uniques = [
            'contacts' => ['contacts_owner_phone_unique', 'contacts_owner_wa_user_unique'],
            'tags' => ['tags_owner_name_unique'],
            'message_templates' => ['message_templates_owner_name_language_unique'],
            'conversations' => ['conversations_owner_contact_unique'],
            'whatsapp_configs' => ['whatsapp_configs_phone_number_unique', 'whatsapp_configs_owner_unique'],
            'ai_configs' => ['ai_configs_owner_unique'],
            'crm_settings' => ['crm_settings_owner_key_unique'],
            'ai_knowledge_chunks' => ['ai_knowledge_chunks_document_index_unique'],
        ];

        foreach ($uniques as $table => $names) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach (Schema::getIndexes($table) as $index) {
                if (in_array($index['name'], $names, true)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($index['name']));
                }
            }
        }
    }
};
