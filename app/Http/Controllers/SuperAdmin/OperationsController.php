<?php

// Ye Super Admin ke organization operations pages aur disable actions handle karta hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Support\CsvExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class OperationsController extends Controller
{
    private const RESOURCES = [
        'conversations' => ['conversations', ['status', 'assigned_agent_id', 'last_message_at']],
        'messages' => ['messages', ['status', 'sender_type', 'content_type', 'conversation_id', 'error_code', 'created_at']],
        'failed-messages' => ['messages', ['status', 'sender_type', 'content_type', 'conversation_id', 'error_code', 'created_at']],
        'ai-configurations' => ['ai_configs', ['provider', 'model', 'is_active', 'auto_reply_enabled']],
        'api-keys' => ['api_keys', ['name', 'key_prefix', 'is_active', 'last_used_at', 'expires_at', 'revoked_at']],
        'api-requests' => ['enquiry_api_logs', ['enquiry_id', 'enquiry_type', 'phone', 'template_name', 'api_key_id', 'source', 'status', 'whatsapp_message_id', 'http_status', 'error_code', 'created_at']],
        'webhooks' => ['webhook_endpoints', ['is_active', 'last_delivery_at', 'failure_count']],
        'webhook-events' => ['whatsapp_webhook_events', ['event_type', 'phone_number_id', 'message_id', 'status', 'created_at', 'processed_at']],
        'enquiry-mappings' => ['enquiry_template_mappings', ['enquiry_type', 'message_template_id']],
    ];

    // Selected organization ka operations page dikhata hai.
    public function workspaceIndex(Request $request, Organization $organization, string $resource)
    {
        return $this->index($request, $resource, $organization);
    }

    // Operations ke selected resource ki list fetch karta hai.
    public function index(Request $request, string $resource, ?Organization $organization = null)
    {
        [$table, $columns] = self::RESOURCES[$resource];
        $filters = $request->validate([
            'organization_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', 'string', 'max:32'],
        ]);
        if ($organization) {
            $filters['organization_id'] = $organization->id;
        }
        $query = DB::table($table.' as records')
            ->join('organizations as org', 'org.owner_user_id', '=', 'records.owner_id')
            ->select(['records.id', 'org.id as organization_id', 'org.name as organization'])
            ->addSelect(array_map(fn ($column) => 'records.'.$column, $columns));
        if ($resource === 'failed-messages') {
            $query->where('records.status', 'failed');
        }
        if ($table === 'messages') {
            $query->leftJoin('conversations as thread', fn ($join) => $join->on('thread.id', '=', 'records.conversation_id')->on('thread.owner_id', '=', 'records.owner_id'))
                ->leftJoin('contacts as person', fn ($join) => $join->on('person.id', '=', 'thread.contact_id')->on('person.owner_id', '=', 'records.owner_id'))
                ->addSelect('person.phone as phone');
            array_unshift($columns, 'phone');
        }
        if ($filters['organization_id'] ?? null) {
            $query->where('org.id', $filters['organization_id']);
        }
        if ($resource === 'webhook-events') {
            $query->where('records.created_at', '>=', now()->subDays(30));
        }
        $report = in_array($resource, ['messages', 'failed-messages', 'api-requests', 'webhook-events'], true);
        $statuses = [];
        if ($report) {
            if ($resource !== 'failed-messages') {
                $statuses = (clone $query)->select('records.status')->distinct()->orderBy('records.status')->pluck('records.status');
            }
            if ($resource !== 'failed-messages' && ($filters['status'] ?? '') !== '') {
                $query->where('records.status', $filters['status']);
            }
            $query->when($filters['from'] ?? null, fn ($rows, $date) => $rows->where('records.created_at', '>=', $date))
                ->when($filters['to'] ?? null, fn ($rows, $date) => $rows->where('records.created_at', '<', \Carbon\CarbonImmutable::parse($date)->addDay()));
            if ($request->boolean('export')) {
                return response()->streamDownload(function () use ($query, $columns): void {
                    $stream = fopen('php://output', 'wb');
                    CsvExport::writeRow($stream, ['ID', 'Organization', ...$columns]);
                    foreach ($query->lazyById(500, 'records.id', 'id') as $row) {
                        CsvExport::writeRow($stream, [$row->id, $row->organization, ...array_map(fn ($column) => $row->{$column}, $columns)]);
                    }
                    fclose($stream);
                }, $resource.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
            }
        }

        return Inertia::render('SuperAdmin/Operations', [
            'organizationContext' => $organization ? app(\App\Services\SuperAdmin\OrganizationService::class)->context($organization) : null,
            'resource' => $resource,
            'report' => $report,
            'statuses' => $statuses,
            'columns' => $columns,
            'records' => $query->orderByDesc('records.id')->simplePaginate(25)->withQueryString(),
            'filters' => $filters,
        ]);
    }

    // Selected operations resource disable karta hai.
    public function disable(Organization $organization, string $resource, int $record)
    {
        [$table, $matches, $changes] = match ($resource) {
            'ai-configurations' => ['ai_configs', ['auto_reply_enabled' => true], ['auto_reply_enabled' => false]],
            'api-keys' => ['api_keys', ['revoked_at' => null], ['is_active' => false, 'revoked_at' => now()]],
            'webhooks' => ['webhook_endpoints', ['is_active' => true], ['is_active' => false]],
            default => abort(404),
        };
        DB::transaction(function () use ($table, $organization, $record, $matches, $changes): void {
            $query = DB::table($table)->where('owner_id', $organization->owner_user_id)->where('id', $record);
            abort_unless((clone $query)->lockForUpdate()->first(['id']), 404);
            $query->where($matches)->update($changes + ['updated_at' => now()]);
        });

        Log::info('super_admin.integration_disable', [
            'actor_id' => request()->user()->id, 'organization_id' => $organization->id,
            'resource' => $resource, 'record_id' => $record,
        ]);

        return back()->with('success', 'Integration action applied.');
    }
}
