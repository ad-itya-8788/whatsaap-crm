<?php

// Ye platform aur organization level par reporting data deta hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Support\CsvExport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ReportsController extends Controller
{
    // Platform ya selected organization ki report dikhata hai.
    public function index(Request $request, ?Organization $organization = null)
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

        if ($request->boolean('export')) {
            return response()->streamDownload(function () use ($metrics): void {
                $stream = fopen('php://output', 'wb');
                CsvExport::writeRow($stream, ['Metric', 'Total in selected range', 'Previous period (if selected)']);
                foreach ($metrics as $metric) {
                    CsvExport::writeRow($stream, array_values($metric));
                }
                fclose($stream);
            }, 'platform-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $records = null;
        $recordColumns = [];
        if ($workspace && $tab === 'messages') {
            $recordColumns = ['phone', 'content_type', 'sender_type', 'status', 'error_code', 'created_at'];
            $query = DB::table('messages as m')->where('m.owner_id', $workspace->owner_user_id)
                ->leftJoin('conversations as c', fn ($join) => $join->on('c.id', '=', 'm.conversation_id')->on('c.owner_id', '=', 'm.owner_id'))
                ->leftJoin('contacts as p', fn ($join) => $join->on('p.id', '=', 'c.contact_id')->on('p.owner_id', '=', 'm.owner_id'))
                ->select(['m.id', 'p.phone', 'm.content_type', 'm.sender_type', 'm.status', 'm.error_code', 'm.created_at']);
            $records = $query->when($days, fn ($rows) => $rows->where('m.created_at', '>=', $start)->where('m.created_at', '<', $end))
                ->orderByDesc('m.id')->paginate(25)->withQueryString();
        } elseif ($workspace && $tab === 'broadcasts') {
            $recordColumns = ['name', 'template', 'total', 'pending', 'sent', 'delivered', 'read', 'failed', 'status', 'created_at'];
            $query = DB::table('broadcasts as b')->where('b.owner_id', $workspace->owner_user_id)
                ->leftJoin('message_templates as t', fn ($join) => $join->on('t.id', '=', 'b.template_id')->on('t.owner_id', '=', 'b.owner_id'))
                ->select(['b.id', 'b.name', 't.name as template', 'b.total', 'b.status', 'b.created_at']);
            foreach (['pending' => ['pending', 'queued', 'processing'], 'sent' => ['sent'], 'delivered' => ['delivered'], 'read' => ['read'], 'failed' => ['failed']] as $column => $statuses) {
                $query->selectSub(DB::table('broadcast_recipients')->selectRaw('COUNT(*)')
                    ->whereColumn('broadcast_id', 'b.id')->where('owner_id', $workspace->owner_user_id)->whereIn('status', $statuses), $column);
            }
            $records = $query->when($days, fn ($rows) => $rows->where('b.created_at', '>=', $start)->where('b.created_at', '<', $end))
                ->orderByDesc('b.id')->paginate(25)->withQueryString();
        } elseif ($workspace && $tab === 'templates') {
            $recordColumns = ['name', 'category', 'language', 'status', 'created_at'];
            $records = $this->workspaceTable('message_templates', $workspace)
                ->when($days, fn ($rows) => $rows->where('created_at', '>=', $start)->where('created_at', '<', $end))
                ->orderByDesc('id')->paginate(25, ['id', ...$recordColumns])->withQueryString();
        }

        return Inertia::render('SuperAdmin/Reports', [
            'organizationContext' => $workspace ? app(\App\Services\SuperAdmin\OrganizationService::class)->context($workspace) : null,
            'metrics' => $metrics,
            'filters' => ['days' => $days, 'organization_id' => $organizationId, 'tab' => $tab],
            'organization' => $organization?->name,
            'records' => $records,
            'recordColumns' => $recordColumns,
        ]);
    }

    // Organization mili ho to report query ko uske owner tak filter karta hai.
    private function workspaceTable(string $table, ?Organization $organization): Builder
    {
        return DB::table($table)->when($organization, fn ($query) => $query->where('owner_id', $organization->owner_user_id));
    }
}
