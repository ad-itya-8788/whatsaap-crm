<?php

// Ye platform aur organization level par reporting data deta hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\SuperAdmin\OrganizationReport;
use App\Services\SuperAdmin\OrganizationReportFiles;
use App\Services\SuperAdmin\OrganizationService;
use App\Support\SpreadsheetExport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ReportsController extends Controller
{
    public function index(Request $request, ?Organization $organization = null)
    {
        if ($request->boolean('export')) {
            return $this->legacyExport($request, $organization);
        }
        $filters = $request->validate([
            'days' => ['nullable', 'integer', Rule::in([7, 30, 90])],
            'organization_id' => ['nullable', 'integer', 'min:1'],
            'tab' => ['nullable', Rule::in(['overview', ...array_keys(OrganizationReport::TABS)])],
        ]);
        $selected = $organization ?? (isset($filters['organization_id']) ? Organization::findOrFail($filters['organization_id']) : null);
        $today = CarbonImmutable::today();
        $days = (int) ($filters['days'] ?? 30);

        return Inertia::render('SuperAdmin/Reports', [
            'organizationContext' => $organization ? app(OrganizationService::class)->context($organization) : null,
            'initialOrganization' => $selected?->only(['id', 'name', 'status']),
            'filters' => ['organization_id' => $selected?->id, 'days' => $days, 'tab' => $filters['tab'] ?? 'overview'],
            'range' => ['from' => $today->subDays($days - 1)->toDateString(), 'to' => $today->toDateString()],
        ]);
    }

    public function organizations(Request $request)
    {
        $search = trim($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '');
        return response()->json(Organization::query()->select('id', 'name', 'status')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($filter) use ($search): void {
                    $like = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                    $filter->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$like]);
                    if (ctype_digit($search) && strlen($search) < 19) {
                        $filter->orWhere('id', (int) $search);
                    }
                });
            })->orderBy('name')->orderBy('id')->limit(25)->get())->header('Cache-Control', 'private, no-store');
    }

    public function data(Request $request, Organization $organization, OrganizationReport $reports)
    {
        $range = $this->range($request);
        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(['overview', ...array_keys(OrganizationReport::TABS)])],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'refresh' => ['nullable', 'boolean'],
        ]);
        $tab = $filters['tab'] ?? 'overview';
        $refresh = $request->boolean('refresh');
        $data = $tab === 'overview'
            ? $reports->summary($organization, $range['from'], $range['to'], $refresh)
            : $reports->details($organization, $range['from'], $range['to'], $tab, (int) ($filters['page'] ?? 1), $refresh);

        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function createExport(Request $request, Organization $organization, OrganizationReportFiles $files)
    {
        $range = $this->range($request);
        $format = $request->validate(['format' => ['required', Rule::in(['xlsx', 'pdf'])]])['format'];
        $export = $files->request($organization, (int) $request->user()->id, $range, $format);
        return response()->json($this->exportPayload($export), in_array($export->status, ['queued', 'processing'], true) ? 202 : 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function exportStatus(Request $request, string $export)
    {
        return response()->json($this->exportPayload($this->findExport($request, $export)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function downloadExport(Request $request, string $export, OrganizationReportFiles $files)
    {
        $record = $this->findExport($request, $export);
        abort_unless($record->status === 'ready' && (int) $record->rows_total === 0
            && Storage::disk('local')->exists($files->path($record)), 404);
        return Storage::disk('local')->download($files->path($record),
            "organization-overview-{$record->organization_id}-{$record->date_from}-{$record->date_to}.{$record->format}",
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
                'Content-Type' => $record->format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function findExport(Request $request, string $id): object
    {
        $record = DB::table('organization_report_exports as e')
            ->join('organizations as o', fn ($join) => $join->on('o.id', '=', 'e.organization_id')->on('o.owner_user_id', '=', 'e.owner_id'))
            ->where('e.id', $id)->where('e.requested_by', $request->user()->id)->select('e.*')->first();
        abort_unless($record, 404);
        abort_if(now()->greaterThanOrEqualTo(CarbonImmutable::parse($record->expires_at)), 410, 'This report export has expired.');
        return $record;
    }

    private function exportPayload(object $export): array
    {
        return [
            'id' => $export->id, 'status' => $export->status, 'format' => $export->format,
            'rows_written' => (int) $export->rows_written, 'rows_total' => (int) $export->rows_total,
            'download_url' => $export->status === 'ready' && (int) $export->rows_total === 0
                ? route('super-admin.reports.export.download', $export->id, false) : null,
        ];
    }

    private function range(Request $request): array
    {
        $range = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
        ]);
        if (CarbonImmutable::parse($range['from'])->diffInDays(CarbonImmutable::parse($range['to'])) > 365) {
            throw \Illuminate\Validation\ValidationException::withMessages(['to' => 'Select a range of up to 366 days.']);
        }
        return $range;
    }

    private function legacyExport(Request $request, ?Organization $organization = null)
    {
        $workspace = $organization;
        $filters = $request->validate([
            'days' => ['nullable', 'integer', Rule::in([7, 30, 90])],
            'organization_id' => ['nullable', 'integer', 'min:1'],
            'tab' => ['nullable', Rule::in(['messages', 'broadcasts', 'templates'])],
        ]);
        $days = (int) ($filters['days'] ?? 0);
        $organizationId = $workspace?->id ?? ($filters['organization_id'] ?? null);
        $organization = $workspace ?? ($organizationId ? Organization::query()->findOrFail($organizationId) : null);
        $end = CarbonImmutable::now()->startOfDay()->addDay();
        $start = $end->subDays($days);
        $previous = $start->subDays($days);
        $resources = [
            'Organizations created' => DB::table('organizations')->when($organization, fn ($query) => $query->where('id', $organization->id)),
            'Users registered' => DB::table('users')->when($organization, fn ($query) => $query->where(fn ($users) =>
                $users->where('owner_id', $organization->owner_user_id)->orWhere('id', $organization->owner_user_id))),
            'Messages' => $this->workspaceTable('messages', $organization),
            'Failed messages' => $this->workspaceTable('messages', $organization)->where('status', 'failed'),
            'Delivered or read messages' => $this->workspaceTable('messages', $organization)->whereIn('status', ['delivered', 'read']),
            'Templates created' => $this->workspaceTable('message_templates', $organization),
            'Broadcasts created' => $this->workspaceTable('broadcasts', $organization),
            'API records' => $this->workspaceTable('enquiry_api_logs', $organization),
        ];
        $tab = $filters['tab'] ?? '';
        if ($tab === 'messages') {
            $resources = ['Messages' => $resources['Messages']];
            $resources['Received messages'] = $this->workspaceTable('messages', $organization)->where('sender_type', 'customer');
            $outgoing = $this->workspaceTable('messages', $organization)->whereIn('sender_type', ['agent', 'bot']);
            $resources['Outgoing messages'] = clone $outgoing;
            foreach (['pending', 'sent', 'delivered', 'read', 'failed'] as $status) {
                $resources[ucfirst($status)] = (clone $outgoing)->where('status', $status);
            }
        } elseif ($tab === 'broadcasts') {
            $resources = ['Broadcasts created' => $resources['Broadcasts created']];
            foreach (['draft', 'queued', 'sending', 'completed', 'failed'] as $status) {
                $resources[ucfirst($status).' broadcasts'] = $this->workspaceTable('broadcasts', $organization)->where('status', $status);
            }
        } elseif ($tab === 'templates') {
            $resources = ['Templates created' => $resources['Templates created']];
            foreach (['APPROVED', 'PENDING', 'REJECTED'] as $status) {
                $resources[ucfirst(strtolower($status)).' templates'] = $this->workspaceTable('message_templates', $organization)->where('status', $status);
            }
        }

        $metrics = [];
        foreach ($resources as $label => $query) {
            if (! $days) {
                $metrics[] = ['label' => $label, 'current' => $query->count(), 'previous' => null];
                continue;
            }
            $result = $query->where('created_at', '>=', $previous)->where('created_at', '<', $end)
                ->selectRaw('SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS current_total, SUM(CASE WHEN created_at < ? THEN 1 ELSE 0 END) AS previous_total', [$start, $start])
                ->first();
            $metrics[] = ['label' => $label, 'current' => (int) $result->current_total, 'previous' => (int) $result->previous_total];
        }

        return SpreadsheetExport::download('platform-report', 'Platform report', function (callable $write) use ($metrics): void {
            $write(['Metric', 'Total in selected range', 'Previous period (if selected)']);
            foreach ($metrics as $metric) {
                $write(array_values($metric));
            }
        }, $request->query('format') === 'xlsx');
    }

    // Organization mili ho to report query ko uske owner tak filter karta hai.
    private function workspaceTable(string $table, ?Organization $organization): Builder
    {
        return DB::table($table)->when($organization, fn ($query) => $query->where('owner_id', $organization->owner_user_id));
    }
}
