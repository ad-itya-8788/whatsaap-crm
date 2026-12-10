<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AutomationEvent;
use App\Models\AutomationFlow;
use App\Models\AutomationSession;
use App\Models\AutomationVersion;
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Models\Tag;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\Automation\AutomationEngine;
use App\Services\Automation\FlowGraph;
use App\Support\AccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AutomationController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $owner = AccountContext::currentOwnerId();
        abort_unless($owner, 403);

        return response()->json($this->monitor($request, $owner));
    }

    public function platform(Request $request): JsonResponse
    {
        return response()->json($this->monitor($request, null));
    }

    private function monitor(Request $request, ?int $owner): array
    {
        $filters = $request->validate([
            'organization' => ['nullable', 'integer', 'min:1'],
            'section' => ['nullable', Rule::in(['overview', 'flows', 'sessions', 'logs'])],
            'session' => ['nullable', 'integer', 'min:1'],
            'session_status' => ['nullable', Rule::in(['open', 'active', 'waiting', 'sending', 'delayed', 'handover', 'completed', 'terminated', 'failed', 'expired'])],
            'page' => ['nullable', 'integer', 'between:1,100000'],
        ]);
        $admin = $owner === null;
        $orgs = DB::table('organizations')->select('id', 'owner_user_id', 'name');
        $scope = (clone $orgs)->when($admin && isset($filters['organization']),
            fn ($query) => $query->where('id', $filters['organization']));

        $flows = $this->scoped('automation_flows', $owner, $scope);
        $sessions = $this->scoped('automation_sessions', $owner, $scope);
        $logs = $this->scoped('automation_events', $owner, $scope);
        $flowCounts = (clone $flows)->whereNull('a.deleted_at')->select('a.active')->selectRaw('count(*) as total')
            ->groupBy('a.active')->pluck('total', 'active');
        $sessionCounts = (clone $sessions)->select('a.status')->selectRaw('count(*) as total')
            ->groupBy('a.status')->pluck('total', 'status');
        $eventCounts = (clone $logs)->whereIn('a.event', ['failed', 'handover'])->select('a.event')
            ->selectRaw('count(*) as total')->groupBy('a.event')->pluck('total', 'event');
        $sent = (clone $logs)->where('a.event', 'queued')
            ->join('messages as m', fn ($join) => $join->on('m.id', '=', 'a.outbound_id')->on('m.owner_id', '=', 'a.owner_id'))
            ->whereNotNull('m.message_id')->count();
        $counts = [
            'flows' => (int) $flowCounts->sum(),
            'active_flows' => (int) ($flowCounts[1] ?? 0),
            'inactive_flows' => (int) ($flowCounts[0] ?? 0),
            'active_sessions' => (int) $sessionCounts->only(['active', 'waiting', 'sending', 'delayed'])->sum(),
            'completed_sessions' => (int) ($sessionCounts['completed'] ?? 0),
            'sent' => $sent,
            'failures' => (int) ($eventCounts['failed'] ?? 0),
            'handovers' => (int) ($eventCounts['handover'] ?? 0),
        ];

        $section = $filters['section'] ?? 'overview';
        $page = match ($section) {
            'flows' => $flows->whereNull('a.deleted_at')
                ->leftJoin('whatsapp_configs as w', fn ($join) => $join->on('w.id', '=', 'a.connection_id')->on('w.owner_id', '=', 'a.owner_id'))
                ->select('a.id', 'a.owner_id', 'a.name', 'a.active', 'a.published_version_id', 'a.updated_at', 'a.priority', 'w.phone_number_id'),
            'sessions' => $this->sessionQuery($sessions)->when($filters['session_status'] ?? null,
                fn ($query, $status) => $status === 'open' ? $query->where('a.slot', 1) : $query->where('a.status', $status)),
            'logs' => $this->logQuery($logs, $filters['session'] ?? null),
            default => null,
        };
        if (! $admin && in_array($section, ['sessions', 'logs'], true)) {
            abort_unless($request->user()->hasPermission('automations', $section), 403);
        }

        return [
            'counts' => $counts,
            'page' => $page?->orderByDesc('a.id')->simplePaginate(25),
            'organizations' => $admin ? $orgs->orderBy('name')->get() : [],
        ];
    }

    private function scoped(string $table, ?int $owner, $scope)
    {
        return DB::table("$table as a")->when($owner !== null,
            fn ($query) => $query->where('a.owner_id', $owner),
            fn ($query) => $query->whereIn('a.owner_id', (clone $scope)->select('owner_user_id')));
    }

    private function sessionQuery($query)
    {
        return $query->join('automation_versions as v', 'v.id', '=', 'a.version_id')
            ->join('automation_flows as f', 'f.id', '=', 'v.flow_id')
            ->select('a.id', 'a.owner_id', 'a.conversation_id', 'a.phone_number_id', 'a.status', 'a.node',
                'a.updated_at', 'a.expires_at', 'a.slot', 'f.name as flow', 'v.number as version');
    }

    private function logQuery($query, ?int $session)
    {
        return $query->leftJoin('automation_sessions as s', 's.id', '=', 'a.session_id')
            ->leftJoin('automation_versions as v', 'v.id', '=', 's.version_id')
            ->leftJoin('automation_flows as f', 'f.id', '=', 'v.flow_id')
            ->leftJoin('messages as m', fn ($join) => $join->on('m.id', '=', 'a.outbound_id')->on('m.owner_id', '=', 'a.owner_id'))
            ->when($session, fn ($query, $id) => $query->where('a.session_id', $id))
            ->where('a.event', '!=', 'unmatched')
            ->select('a.id', 'a.owner_id', 'a.session_id', 'a.node', 'a.event', 'a.reason', 'a.created_at',
                'f.name as flow', 's.phone_number_id', 'm.status as message_status', 'm.error_code');
    }

    public function executions(AutomationFlow $automation): JsonResponse
    {
        $versions = AutomationVersion::where('flow_id', $automation->id)->select('id');
        $sessions = $this->sessionQuery($this->scoped('automation_sessions', AccountContext::currentOwnerId(), DB::table('organizations')))
            ->leftJoin('conversations as chat', 'chat.id', '=', 'a.conversation_id')
            ->leftJoin('contacts as contact', fn ($join) => $join->on('contact.id', '=', 'chat.contact_id')->on('contact.owner_id', '=', 'a.owner_id'))
            ->whereIn('a.version_id', $versions)
            ->addSelect('contact.name as customer', 'contact.phone', 'a.created_at', 'a.version_id')
            ->selectSub(DB::table('automation_events as e')->select('reason')->whereColumn('e.session_id', 'a.id')
                ->whereColumn('e.owner_id', 'a.owner_id')->where('e.event', 'failed')->orderByDesc('e.id')->limit(1), 'error_reason')
            ->selectSub(DB::table('automation_events as e')->select('event')->whereColumn('e.session_id', 'a.id')
                ->whereColumn('e.owner_id', 'a.owner_id')->where('e.event', 'manual_start')->limit(1), 'manual_trigger')
            ->orderByDesc('a.id')->simplePaginate(20);
        $graphs = AutomationVersion::whereIn('id', $sessions->getCollection()->pluck('version_id')->unique())->get(['id', 'graph'])->keyBy('id');
        $sessions->through(function ($session) use ($graphs) {
            $graph = $graphs->get($session->version_id)?->graph ?? [];
            $node = collect($graph['nodes'] ?? [])->firstWhere('id', $session->node);
            $session->trigger = $session->manual_trigger ? 'manual' : ($graph['trigger']['type'] ?? null);
            $session->node_name = $node['name'] ?? null;
            $session->node_type = $node['type'] ?? null;
            $session->completed_at = $session->slot === null ? $session->updated_at : null;
            $session->duration_ms = (int) \Illuminate\Support\Carbon::parse($session->created_at)
                ->diffInMilliseconds($session->completed_at ?? now());
            unset($session->manual_trigger);
            return $session;
        });

        return response()->json($sessions);
    }

    public function execution(AutomationFlow $automation, AutomationSession $session): JsonResponse
    {
        $version = $session->version;
        abort_unless($version && (int) $version->flow_id === (int) $automation->id, 404);
        $events = $this->logQuery($this->scoped('automation_events', AccountContext::currentOwnerId(), DB::table('organizations')), $session->id)
            ->addSelect('a.outbound_id', 'a.inbound_id')->orderBy('a.id')->limit(500)->get();
        $session->loadMissing('conversation.contact');
        $finished = $session->slot === null;

        return response()->json([
            'id' => $session->id, 'status' => $session->status, 'current_node' => $session->node,
            'version' => $version->number, 'graph' => $version->graph, 'events' => $events,
            'started_at' => $session->created_at, 'completed_at' => $finished ? $session->updated_at : null,
            'duration_ms' => (int) $session->created_at->diffInMilliseconds($finished ? $session->updated_at : now()),
            'customer' => $session->conversation?->contact?->only(['name', 'phone']),
            'variables' => $session->variables,
        ]);
    }

    public function options(): JsonResponse
    {
        $viewByRole = [];
        $agents = User::inWorkspace(AccountContext::currentOwnerId())->where('is_active', true)
            ->with('assignedRole')->orderBy('name')->get(['id', 'role_id', 'owner_id', 'name', 'is_active'])
            ->filter(function (User $member) use (&$viewByRole): bool {
                return $viewByRole[$member->role_id] ??= $member->hasModuleAccess('inbox');
            })->map->only(['id', 'name'])->values();

        return response()->json([
            'accounts' => WhatsappConfig::where('status', 'connected')->get(['id', 'phone_number_id']),
            'templates' => MessageTemplate::approved()->get(['id', 'name', 'language', 'body_text', 'header_type', 'header_content', 'buttons']),
            'agents' => $agents,
            'tags' => Tag::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(AutomationFlow $automation): JsonResponse
    {
        return response()->json($automation->only(['id', 'name', 'draft', 'revision', 'active', 'published_version_id']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        abort_if(AutomationFlow::count() >= 100, 422, 'A workspace can have up to 100 flows.');
        $flow = AutomationFlow::create(['name' => $data['name'], 'draft' => $this->starter()]);

        return response()->json($flow->only(['id', 'name', 'draft', 'revision', 'active', 'published_version_id']), 201);
    }

    public function duplicate(AutomationFlow $automation): JsonResponse
    {
        abort_if(AutomationFlow::count() >= 100, 422, 'A workspace can have up to 100 flows.');
        $flow = AutomationFlow::create(['name' => mb_substr($automation->name, 0, 112).' (copy)', 'draft' => $automation->draft]);

        return response()->json($flow->only(['id', 'name', 'draft', 'revision', 'active', 'published_version_id']), 201);
    }

    public function update(Request $request, AutomationFlow $automation): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'draft' => ['required', 'array'],
            'revision' => ['required', 'integer', 'min:1'],
            'draft.trigger' => ['required', 'array'],
            'draft.trigger.type' => ['required', Rule::in(FlowGraph::TRIGGERS)],
            'draft.trigger.value' => ['nullable', 'string', 'max:200'],
            'draft.priority' => ['required', 'integer', 'between:1,1000'],
            'draft.timeout_minutes' => ['required', 'integer', 'between:1,10080'],
            'draft.connection_id' => ['nullable', 'integer', 'min:1'],
            'draft.fallback' => ['nullable', 'string', 'max:4096'],
            'draft.nodes' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'draft.nodes.*.id' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/', 'distinct:strict'],
            'draft.nodes.*.type' => ['required', Rule::in(FlowGraph::TYPES)],
            'draft.nodes.*.name' => ['nullable', 'string', 'max:100'],
            'draft.viewport' => ['nullable', 'array:x,y,zoom'],
            'draft.viewport.x' => ['required_with:draft.viewport', 'numeric', 'between:-50000,50000'],
            'draft.viewport.y' => ['required_with:draft.viewport', 'numeric', 'between:-50000,50000'],
            'draft.viewport.zoom' => ['required_with:draft.viewport', 'numeric', 'between:0.16,2.6'],
            'draft.nodes.*.x' => ['required', 'numeric', 'between:-8000,8000'],
            'draft.nodes.*.y' => ['required', 'numeric', 'between:-8000,8000'],
            'draft.nodes.*.config' => ['present', 'array'],
            'draft.nodes.*.edges' => ['present', 'array'],
        ]);
        abort_if(strlen(json_encode($data['draft'], JSON_THROW_ON_ERROR)) > 100000, 422, 'The draft is too large.');
        $changed = AutomationFlow::whereKey($automation->id)->where('revision', $data['revision'])->update([
            'name' => $data['name'], 'draft' => json_encode($data['draft'], JSON_THROW_ON_ERROR), 'revision' => DB::raw('revision + 1'),
        ]);
        abort_unless($changed, 409, 'This draft changed. Reopen it before saving again.');

        return $this->show($automation->refresh());
    }

    public function publish(Request $request, AutomationFlow $automation): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        return DB::transaction(function () use ($data, $automation): JsonResponse {
            $flow = AutomationFlow::lockForUpdate()->findOrFail($automation->id);
            abort_unless((int) $flow->revision === (int) $data['revision'], 409, 'This draft changed. Reopen it before publishing.');
            $graph = FlowGraph::validate($flow->draft);
            $number = (int) AutomationVersion::where('flow_id', $flow->id)->max('number') + 1;
            $version = AutomationVersion::create(['flow_id' => $flow->id, 'number' => $number, 'graph' => $graph]);
            $flow->update([
                'published_version_id' => $version->id, 'priority' => $graph['priority'], 'connection_id' => $graph['connection_id'] ?? null,
                'trigger_type' => $graph['trigger']['type'], 'trigger_value' => $graph['trigger']['value'] ?? null,
            ]);
            AutomationEngine::signal((int) $flow->owner_id);

            return $this->show($flow);
        }, 3);
    }

    public function activation(Request $request, AutomationFlow $automation): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        return DB::transaction(function () use ($data, $automation): JsonResponse {
            $flow = AutomationFlow::lockForUpdate()->findOrFail($automation->id);
            abort_if($data['active'] && ! $flow->published_version_id, 422, 'Publish this flow first.');
            $flow->update(['active' => $data['active']]);
            AutomationEngine::signal((int) $flow->owner_id);

            return $this->show($flow);
        }, 3);
    }

    public function destroy(AutomationFlow $automation): JsonResponse
    {
        DB::transaction(function () use ($automation): void {
            $flow = AutomationFlow::lockForUpdate()->findOrFail($automation->id);
            $versions = AutomationVersion::where('flow_id', $flow->id)->select('id');
            abort_if($flow->active || AutomationSession::whereIn('version_id', $versions)->where('slot', 1)->exists(),
                409, 'Deactivate the flow and finish any active or held sessions first.');
            $flow->delete();
            AutomationEngine::signal((int) $flow->owner_id);
        }, 3);

        return response()->json(['deleted' => true]);
    }

    public function testFlow(Request $request, AutomationEngine $engine): JsonResponse
    {
        $data = $request->validate([
            'graph' => ['required', 'array'], 'name' => ['nullable', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:30'],
            'incoming' => ['nullable', 'string', 'max:4096'],
            'replies' => ['nullable', 'array', 'list', 'max:50'], 'replies.*' => ['required', 'string', 'max:1024'],
        ]);
        try {
            return response()->json($engine->simulate(FlowGraph::validate($data['graph']), $data));
        } catch (\DomainException $error) {
            throw \Illuminate\Validation\ValidationException::withMessages(['graph' => $error->getMessage()]);
        }
    }

    public function start(Request $request, AutomationFlow $automation, AutomationEngine $engine): JsonResponse
    {
        $data = $request->validate(['conversation_id' => ['required', 'integer', 'min:1']]);
        return response()->json($engine->start((int) $data['conversation_id'], $automation), 201);
    }

    public function session(Request $request, AutomationSession $session, AutomationEngine $engine): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:resume,terminate']]);
        $engine->manage($session, $data['action']);

        return response()->json(['status' => $session->refresh()->status]);
    }

    public function inboxStatus(Conversation $conversation): JsonResponse
    {
        $status = AutomationSession::where('conversation_id', $conversation->id)->where('slot', 1)->value('status');

        return response()->json(['status' => $status])->header('Cache-Control', 'private, no-store');
    }

    public function contacts(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $search = trim($data['q'] ?? '');
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
        $conversations = Conversation::query()
            ->join('contacts as c', fn ($join) => $join->on('c.id', '=', 'conversations.contact_id')->on('c.owner_id', '=', 'conversations.owner_id'))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->whereRaw("c.name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("c.phone LIKE ? ESCAPE '!'", [$pattern])))
            ->when(! $request->user()->isOwner(), fn ($query) => $query->inboxKind(false))
            ->select('conversations.id', 'c.name', 'c.phone')->orderByDesc('conversations.id')->limit(20)->get();

        return response()->json($conversations);
    }

    private function starter(): array
    {
        return [
            'priority' => 100, 'connection_id' => null, 'timeout_minutes' => 1440, 'fallback' => '',
            'trigger' => ['type' => 'incoming', 'value' => ''],
            'nodes' => [['id' => 'start', 'type' => 'start', 'x' => 40, 'y' => 40, 'config' => [], 'edges' => []]],
        ];
    }
}
