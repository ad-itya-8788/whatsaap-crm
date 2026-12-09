<?php

namespace App\Services\SuperAdmin;

use App\Models\Organization;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class OrganizationReportFiles
{
    public function __construct(private readonly OrganizationReportDocuments $documents) {}

    public function request(Organization $organization, int $actor, array $range, string $format): object
    {
        $key = implode(':', ['org-report-export', $organization->id, $actor, $range['from'], $range['to'], $format]);
        $lock = Cache::lock($key, 120);
        abort_unless($lock->get(), 409, 'A matching report export is being prepared.');
        try {
            return $this->create($organization, $actor, $range, $format);
        } finally {
            $lock->release();
        }
    }

    private function create(Organization $organization, int $actor, array $range, string $format): object
    {
        $pending = DB::table('organization_report_exports')->where('requested_by', $actor)
            ->where('organization_id', $organization->id)->where('owner_id', $organization->owner_user_id)
            ->where('date_from', $range['from'])->where('date_to', $range['to'])->where('format', $format)
            ->where('rows_total', 0)->whereIn('status', ['queued', 'processing'])->where('expires_at', '>', now())->first();
        if ($pending) {
            return $pending;
        }
        $id = (string) Str::uuid();
        DB::table('organization_report_exports')->insert([
            'id' => $id, 'organization_id' => $organization->id, 'owner_id' => $organization->owner_user_id,
            'requested_by' => $actor, 'date_from' => $range['from'], 'date_to' => $range['to'],
            'format' => $format, 'status' => 'queued',
            'expires_at' => now()->addHours(2), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Log::info('Organization report export requested', ['id' => $id, 'organization_id' => $organization->id,
            'requested_by' => $actor, 'format' => $format] + $range);

        try {
            $this->generate($id);
        } catch (Throwable $exception) {
            $this->fail($id);
            report($exception);
        }

        return DB::table('organization_report_exports')->find($id);
    }

    public function generate(string $id): void
    {
        $claimed = DB::table('organization_report_exports')->where('id', $id)->where('status', 'queued')
            ->where('expires_at', '>', now())->update(['status' => 'processing', 'updated_at' => now()]);
        if (!$claimed) {
            return;
        }

        $export = DB::table('organization_report_exports')->find($id);
        $org = Organization::query()->whereKey($export->organization_id)->where('owner_user_id', $export->owner_id)->firstOrFail();
        $disk = Storage::disk('local');
        $disk->makeDirectory('organization-reports');
        $path = $this->path($export);
        $this->documents->write($disk->path($path.'.part'), $export, $org);
        if (!$disk->move($path.'.part', $path)) {
            throw new \RuntimeException('Unable to publish the report export.');
        }
        $saved = DB::table('organization_report_exports')->where('id', $id)->where('status', 'processing')
            ->where('expires_at', '>', now())->update(['status' => 'ready', 'rows_written' => 0,
                'rows_total' => 0, 'expires_at' => now()->addDay(), 'updated_at' => now()]);
        if (!$saved) {
            $disk->delete($path);
        }
    }

    public function fail(string $id): void
    {
        $export = DB::table('organization_report_exports')->find($id);
        if (!$export || !in_array($export->status, ['queued', 'processing'], true)) {
            return;
        }
        Storage::disk('local')->delete([$this->path($export), ...$this->temporaryPaths($export)]);
        DB::table('organization_report_exports')->where('id', $id)->whereIn('status', ['queued', 'processing'])
            ->update(['status' => 'failed', 'updated_at' => now()]);
    }

    public function cleanup(): void
    {
        DB::table('organization_report_exports')->where('expires_at', '<=', now())->where('status', '<>', 'expired')
            ->chunkById(100, function ($exports): void {
                foreach ($exports as $export) {
                    $disk = Storage::disk('local');
                    if ($disk->delete([$this->path($export), ...$this->temporaryPaths($export)])) {
                        DB::table('organization_report_exports')->where('id', $export->id)->where('expires_at', '<=', now())
                            ->update(['status' => 'expired', 'updated_at' => now()]);
                    }
                }
            });
    }

    public function path(object $export): string
    {
        return "organization-reports/{$export->id}.{$export->format}";
    }

    private function temporaryPaths(object $export): array
    {
        $part = $this->path($export).'.part';
        return [$part, ...array_map(fn ($sheet) => $part.'.sheet'.$sheet, range(2, count(OrganizationReport::TABS) + 1))];
    }
}
