<?php

namespace App\Services\SuperAdmin;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class OrganizationReport
{
    public const TABS = [
        'messages' => 'Messages', 'broadcasts' => 'Broadcasts', 'api' => 'API Usage',
        'templates' => 'Templates', 'contacts' => 'Contacts', 'team' => 'Team Activity', 'errors' => 'Errors',
    ];

    private const API_SOURCES = ['message', 'enquiry'];

    public function __construct(private readonly OrganizationService $organizations) {}

    public function summary(Organization $organization, string $from, string $to, bool $refresh = false): array
    {
        $key = 'org-report:v1:'.$organization->id.':'.$organization->owner_user_id.':'.$from.':'.$to;
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(2), fn () => $this->calculate($organization, $from, $to));
    }

    private function calculate(Organization $organization, string $from, string $to): array
    {
        $owner = (int) $organization->owner_user_id;
        $end = CarbonImmutable::parse($to)->addDay();
        $start = CarbonImmutable::parse($from);
        $previous = $start->subDays((int) $start->diffInDays($end))->toDateString();
        $endDate = $end->toDateString();

        // Aggregate each message row once. Delivery includes reads, and pending is shown separately.
        $days = $this->window('messages', $owner, $previous, $endDate)
            ->selectRaw("DATE(created_at) AS day, COUNT(*) AS messages,
                SUM(CASE WHEN sender_type = 'customer' THEN 1 ELSE 0 END) AS received,
                SUM(CASE WHEN sender_type IN ('agent','bot') THEN 1 ELSE 0 END) AS outgoing,
                SUM(CASE WHEN sender_type IN ('agent','bot') AND status IN ('delivered','read') THEN 1 ELSE 0 END) AS delivered,
                SUM(CASE WHEN sender_type IN ('agent','bot') AND status = 'read' THEN 1 ELSE 0 END) AS read_count,
                SUM(CASE WHEN sender_type IN ('agent','bot') AND status = 'failed' THEN 1 ELSE 0 END) AS failed,
                SUM(CASE WHEN sender_type IN ('agent','bot') AND status IN ('sent','accepted','delivered','read','failed') THEN 1 ELSE 0 END) AS attempted")
            ->groupByRaw('DATE(created_at)')->get()->keyBy('day');

        $currentDays = $days->filter(fn ($row) => $row->day >= $from);
        $pastDays = $days->filter(fn ($row) => $row->day < $from);
        $current = $this->messageTotals($currentDays);
        $past = $this->messageTotals($pastDays);
        $trend = [];
        for ($day = $start; $day < $end; $day = $day->addDay()) {
            $date = $day->toDateString();
            $row = $days->get($date);
            $trend[] = ['date' => $date, 'messages' => (int) ($row->messages ?? 0),
                'received' => (int) ($row->received ?? 0), 'outgoing' => (int) ($row->outgoing ?? 0)];
        }

        $api = $this->apiQuery($owner, $previous, $endDate)
            ->selectRaw('CASE WHEN created_at >= ? THEN 1 ELSE 0 END AS current_period, http_status, COUNT(*) AS total', [$from])
            ->groupBy('current_period', 'http_status')->get();
        $apiStatuses = ['successful' => 0, 'failed' => 0, 'unconfirmed' => 0];
        foreach ($api->where('current_period', 1) as $row) {
            $status = (int) $row->http_status;
            $category = $status >= 200 && $status < 300 ? 'successful'
                : ($status >= 400 ? 'failed' : 'unconfirmed');
            $apiStatuses[$category] += (int) $row->total;
        }

        $broadcasts = $this->window('broadcasts', $owner, $previous, $endDate)
            ->selectRaw('COUNT(CASE WHEN created_at >= ? THEN 1 END) AS current_count, COUNT(CASE WHEN created_at < ? THEN 1 END) AS previous_count', [$from, $from])->first();
        $contacts = DB::table('contacts')->where('owner_id', $owner)
            ->where('created_at', '<', $endDate)
            ->selectRaw('COUNT(*) AS current_count, COUNT(CASE WHEN created_at < ? THEN 1 END) AS previous_count', [$from])->first();
        $metrics = [
            'messages' => [$current['messages'], $past['messages']],
            'delivered' => [$current['delivered'], $past['delivered']],
            'read' => [$current['read_count'], $past['read_count']],
            'failed' => [$current['failed'], $past['failed']],
            'delivery_rate' => [$this->rate($current['delivered'], $current['attempted']), $this->rate($past['delivered'], $past['attempted'])],
            'contacts' => [(int) $contacts->current_count, (int) $contacts->previous_count],
            'broadcasts' => [(int) $broadcasts->current_count, (int) $broadcasts->previous_count],
            'api' => [array_sum($apiStatuses), (int) $api->where('current_period', 0)->sum('total')],
        ];

        $recentBroadcasts = $this->broadcastQuery($owner, $from, $endDate)->orderByDesc('b.id')->limit(5)->get()
            ->map(fn ($row) => (array) $row + ['delivery_rate' => $this->rate((int) $row->delivered, (int) $row->sent + (int) $row->failed)])->all();
        $topTemplates = $this->templateQuery($owner, $from, $endDate)->orderByDesc('used')->orderBy('template_name')->limit(5)->get()
            ->map(fn ($row) => (array) $row + ['delivery_rate' => $this->rate((int) $row->delivered, (int) $row->attempted)])->all();
        $channels = $this->window('messages', $owner, $from, $endDate)
            ->selectRaw("CASE WHEN sender_type = 'customer' THEN 'Incoming'
                WHEN EXISTS (SELECT 1 FROM broadcast_recipients br WHERE br.message_id = messages.id AND br.owner_id = messages.owner_id) THEN 'Broadcasts'
                WHEN EXISTS (SELECT 1 FROM enquiry_api_logs l WHERE l.message_id = messages.id AND l.owner_id = messages.owner_id AND l.source IN ('message','enquiry')) THEN 'External API'
                ELSE 'Inbox and automation' END AS module, COUNT(*) AS total")
            ->groupBy('module')->pluck('total', 'module')->map(fn ($value) => (int) $value)->all();

        return [
            'organization' => $this->organizations->context($organization) + [
                'created_at' => $organization->created_at?->toDateString(),
                'users' => $this->teamMembers($owner)->count(),
                'plan' => null,
            ],
            'range' => ['from' => $from, 'to' => $to, 'timezone' => config('app.timezone')],
            'metrics' => array_map(fn ($pair) => ['current' => $pair[0], 'previous' => $pair[1]], $metrics),
            'trend' => $trend,
            'delivery' => ['delivered' => $current['delivered'], 'failed' => $current['failed'],
                'awaiting' => max(0, $current['outgoing'] - $current['failed'] - $current['delivered'])],
            'read_rate' => $this->rate($current['read_count'], $current['attempted']),
            'api' => $apiStatuses,
            'channels' => $channels,
            'broadcasts' => $recentBroadcasts,
            'templates' => $topTemplates,
            'errors' => $this->errorQuery($owner, $from, $endDate)->reorder()->selectRaw('COALESCE(error_code, 0) AS code, COUNT(*) AS total')
                ->groupByRaw('COALESCE(error_code, 0)')->orderByDesc('total')->limit(8)->get()->all(),
            'updated_at' => now()->toIso8601String(),
        ];
    }

    public function details(Organization $organization, string $from, string $to, string $tab, int $page, bool $refresh = false): array
    {
        $key = implode(':', ['org-report-tab:v1', $organization->id, $organization->owner_user_id, $from, $to, $tab, $page]);
        if ($refresh) {
            Cache::forget($key);
        }
        return Cache::remember($key, now()->addSeconds(45), fn () => $this->paginate($organization, $from, $to, $tab, $page));
    }

    private function paginate(Organization $organization, string $from, string $to, string $tab, int $page): array
    {
        [$query, $columns, $order] = $this->dataset($organization, $from, $to, $tab);
        $query->orderByDesc($order);
        if (in_array($tab, ['templates', 'team'], true)) {
            $query->orderBy($columns[0]);
        }
        $rows = $query->paginate(25, ['*'], 'page', $page);

        return ['columns' => $columns, 'rows' => $rows->items(), 'page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(), 'total' => $rows->total()];
    }

    public function dataset(Organization $organization, string $from, string $to, string $tab): array
    {
        $owner = (int) $organization->owner_user_id;
        $end = CarbonImmutable::parse($to)->addDay()->toDateString();
        return match ($tab) {
            'messages' => [$this->window('messages', $owner, $from, $end)
                ->select('id', 'sender_type', 'content_type', 'template_name', 'status', 'created_at'),
                ['id', 'sender_type', 'content_type', 'template_name', 'status', 'created_at'], 'id'],
            'broadcasts' => [$this->broadcastQuery($owner, $from, $end),
                ['id', 'name', 'template', 'recipients', 'delivered', 'read', 'failed', 'status', 'created_at'], 'b.id'],
            'api' => [$this->apiQuery($owner, $from, $end)
                ->select('id', 'source', 'request_method', 'request_endpoint', 'http_status', 'status', 'error_code', 'created_at'),
                ['id', 'source', 'request_method', 'request_endpoint', 'http_status', 'status', 'error_code', 'created_at'], 'id'],
            'templates' => [$this->templateQuery($owner, $from, $end),
                ['template_name', 'used', 'delivered', 'read_count', 'failed'], 'used'],
            'contacts' => [$this->window('contacts', $owner, $from, $end)->select('id', 'created_at', 'updated_at'),
                ['id', 'created_at', 'updated_at'], 'id'],
            'team' => [$this->window('messages', $owner, $from, $end)->where('sender_type', 'agent')
                ->whereNotNull('sender_id')->whereIn('sender_id', $this->teamMembers($owner)->select('id'))
                ->selectRaw("sender_id AS member_id, COUNT(*) AS outgoing, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed, MAX(created_at) AS latest_activity")
                ->groupBy('sender_id'),
                ['member_id', 'outgoing', 'failed', 'latest_activity'], 'outgoing'],
            'errors' => [$this->errorQuery($owner, $from, $end)->select('id', 'content_type', 'error_code', 'status', 'created_at'),
                ['id', 'content_type', 'error_code', 'status', 'created_at'], 'id'],
        };
    }

    private function messageTotals($days): array
    {
        $totals = [];
        foreach (['messages', 'received', 'outgoing', 'delivered', 'read_count', 'failed', 'attempted'] as $metric) {
            $totals[$metric] = (int) $days->sum($metric);
        }
        return $totals;
    }

    private function rate(int $count, int $total): ?float
    {
        return $total ? round(100 * $count / $total, 1) : null;
    }

    private function teamMembers(int $owner): Builder
    {
        return DB::table('users')->where(fn (Builder $query) => $query->where('id', $owner)->orWhere('owner_id', $owner));
    }

    private function window(string $table, int $owner, string $from, string $end): Builder
    {
        return DB::table($table)->where('owner_id', $owner)->where('created_at', '>=', $from)->where('created_at', '<', $end);
    }

    private function apiQuery(int $owner, string $from, string $end): Builder
    {
        return $this->window('enquiry_api_logs', $owner, $from, $end)->whereIn('source', self::API_SOURCES);
    }

    private function errorQuery(int $owner, string $from, string $end): Builder
    {
        return $this->window('messages', $owner, $from, $end)->whereIn('sender_type', ['agent', 'bot'])->where('status', 'failed');
    }

    private function broadcastQuery(int $owner, string $from, string $end): Builder
    {
        return DB::table('broadcasts as b')->where('b.owner_id', $owner)
            ->where('b.created_at', '>=', $from)->where('b.created_at', '<', $end)
            ->leftJoin('message_templates as t', fn ($join) => $join->on('t.id', '=', 'b.template_id')->on('t.owner_id', '=', 'b.owner_id'))
            ->select('b.id', 'b.name', 't.name as template', 'b.total as recipients', 'b.sent', 'b.delivered', 'b.read', 'b.failed', 'b.status', 'b.created_at');
    }

    private function templateQuery(int $owner, string $from, string $end): Builder
    {
        return $this->window('messages', $owner, $from, $end)
            ->whereNotNull('template_name')->where('template_name', '<>', '')->whereIn('sender_type', ['agent', 'bot'])
            ->selectRaw("template_name, COUNT(*) AS used,
                SUM(CASE WHEN status IN ('delivered','read') THEN 1 ELSE 0 END) AS delivered,
                SUM(CASE WHEN status = 'read' THEN 1 ELSE 0 END) AS read_count,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
                SUM(CASE WHEN status IN ('sent','accepted','delivered','read','failed') THEN 1 ELSE 0 END) AS attempted")
            ->groupBy('template_name');
    }
}
