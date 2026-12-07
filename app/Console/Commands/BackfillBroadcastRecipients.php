<?php

namespace App\Console\Commands;

use App\Services\BroadcastService;
use Illuminate\Console\Command;

class BackfillBroadcastRecipients extends Command
{
    protected $signature = 'broadcasts:backfill-recipients {--dry-run : Inspect legacy audiences without writing changes}';

    protected $description = 'Move legacy broadcast phone lists into contacts and recipient mappings without sending messages.';

    public function handle(BroadcastService $broadcasts): int
    {
        try {
            $dryRun = (bool) $this->option('dry-run');
            $result = $broadcasts->backfillLegacyRecipients($dryRun);
            $this->table(
                ['Scanned', 'Valid (dry run)', 'Migrated', 'Incomplete', 'Failed'],
                [[
                    $result['scanned'],
                    $result['valid'],
                    $result['migrated'],
                    $result['incomplete'],
                    $result['failed'],
                ]],
            );
            $this->info($dryRun
                ? 'Dry run complete; no database rows were changed or messages dispatched.'
                : 'Backfill complete; no messages were dispatched.');

            return $result['failed'] > 0 || (! $dryRun && $result['incomplete'] > 0)
                ? self::FAILURE
                : self::SUCCESS;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
