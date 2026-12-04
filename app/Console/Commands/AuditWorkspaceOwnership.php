<?php

// Ye file workspace ownership audit ke liye hai.

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditWorkspaceOwnership extends Command
{
    protected $signature = 'workspaces:audit-ownership';

    protected $description = 'Report workspace ownership conflicts without changing records';

    public function handle(): int
    {
        $tables = array_column(Schema::getTables(), 'name');
        $owned = array_filter($tables, fn ($table) => Schema::hasColumn($table, 'owner_id'));
        if (! in_array('roles', $owned, true) || ! in_array('users', $owned, true)) {
            $this->error('The workspace ownership columns are missing.');

            return self::FAILURE;
        }

        $issues = [];
        $ownerRole = DB::table('roles')->where('slug', 'owner')->whereNull('owner_id')->value('id');

        foreach ($owned as $table) {
            $missing = DB::table($table.' as record')->leftJoin('users as workspace', 'record.owner_id', '=', 'workspace.id')
                ->where(fn ($query) => $query->whereNull('workspace.id')->orWhereNull('workspace.role_id')
                    ->orWhere('workspace.role_id', '!=', $ownerRole));
            if ($table === 'users') {
                $missing->where(fn ($query) => $query->whereNull('record.role_id')->orWhere('record.role_id', '!=', $ownerRole));
            }
            if ($table === 'roles') {
                $missing->whereNotIn('record.slug', ['owner', 'agent', 'viewer']);
            }
            $issues[$table.'.workspace'] = $missing->count();

            foreach (Schema::getForeignKeys($table) as $key) {
                $parent = $key['foreign_table'];
                if (count($key['columns']) !== 1 || ! in_array($parent, $owned, true) || in_array($parent, ['users', 'roles'], true)) {
                    continue;
                }
                $column = $key['columns'][0];
                $issues[$table.'.'.$column] = DB::table($table.' as child')
                    ->join($parent.' as parent', 'child.'.$column, '=', 'parent.'.$key['foreign_columns'][0])
                    ->whereColumn('child.owner_id', '!=', 'parent.owner_id')->count();
            }
        }

        if (in_array('contact_tag', $tables, true) && in_array('contacts', $owned, true) && in_array('tags', $owned, true)) {
            $issues['contact_tag.workspace'] = DB::table('contact_tag')
                ->join('contacts', 'contacts.id', '=', 'contact_tag.contact_id')
                ->join('tags', 'tags.id', '=', 'contact_tag.tag_id')
                ->whereColumn('contacts.owner_id', '!=', 'tags.owner_id')->count();
        }

        $issues['users.owner_with_membership'] = DB::table('users')
            ->where('role_id', $ownerRole)->whereNotNull('owner_id')->count();
        $issues['users.foreign_role'] = DB::table('users')
            ->join('roles', 'users.role_id', '=', 'roles.id')
            ->whereNotNull('roles.owner_id')
            ->where(fn ($query) => $query->whereNull('users.owner_id')->orWhereColumn('users.owner_id', '!=', 'roles.owner_id'))
            ->count();
        if (in_array('whatsapp_configs', $owned, true)) {
            $sharedWabas = DB::table('whatsapp_configs')->select('waba_id')
                ->where('status', 'connected')->whereNotNull('waba_id')->groupBy('waba_id')->havingRaw('COUNT(*) > 1');
            $issues['whatsapp_configs.ambiguous_waba'] = DB::query()->fromSub($sharedWabas, 'shared_wabas')->count();
            $issues['whatsapp_configs.missing_waba'] = DB::table('whatsapp_configs')
                ->where('status', 'connected')->whereNull('waba_id')->count();
        }

        $issues = array_filter($issues);
        $this->line(json_encode($issues, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $issues === [] ? self::SUCCESS : self::FAILURE;
    }
}
