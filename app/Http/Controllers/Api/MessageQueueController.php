<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\MessagingException;
use App\Http\Controllers\Controller;
use App\Jobs\SendInboxMessage;
use App\Models\BroadcastRecipient;
use App\Models\EnquiryApiLog;
use App\Models\Message;
use App\Services\BroadcastService;
use App\Services\MessageQueueJobs;
use App\Support\AccountContext;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MessageQueueController extends Controller
{
    private const BUCKETS = ['pending', 'processing', 'sent', 'failed', 'cancelled'];

    public function index(Request $request): JsonResponse
    {
        return $this->listing($request, $this->workspace(), false);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        return $this->listing($request, null, true);
    }

    public function update(Request $request, BroadcastService $broadcasts): JsonResponse
    {
        return $this->mutate($request, $broadcasts, $this->workspace());
    }

    public function adminUpdate(Request $request, BroadcastService $broadcasts): JsonResponse
    {
        return $this->mutate($request, $broadcasts, null);
    }

    private function workspace(): int
    {
        $owner = AccountContext::currentOwnerId();
        abort_unless($owner, 403);

        return $owner;
    }

    private function listing(Request $request, ?int $owner, bool $admin): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::BUCKETS)],
            'source' => ['nullable', Rule::in(['broadcast', 'enquiry', 'inbox', 'automation'])],
            'organization' => ['nullable', 'integer', 'min:1'],
            'account' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'traffic_keys' => ['sometimes', 'array', 'max:40'],
            'traffic_keys.*' => ['string', 'regex:/\A(?:message|broadcast):[1-9][0-9]{0,17}\z/'],
        ]);

        $scope = DB::table('organizations')->select('id', 'owner_user_id', 'name')
            ->when($owner !== null, fn ($query) => $query->where('owner_user_id', $owner));
        $organizations = $admin ? (clone $scope)->orderBy('name')->get() : collect();
        if ($admin && isset($filters['organization'])) {
            $scope->where('id', $filters['organization']);
        }

        $records = $this->records($owner, $scope, $filters);
        $summary = array_fill_keys(self::BUCKETS, 0);
        $accepted = $successful = 0;
        foreach ((clone $records)->select('bucket')->selectRaw("COUNT(*) AS total, SUM(CASE WHEN provider_id IS NOT NULL AND provider_id <> '' THEN 1 ELSE 0 END) AS accepted")->groupBy('bucket')->get() as $count) {
            $summary[$count->bucket] = (int) $count->total;
            $accepted += (int) $count->accepted;
            if ($count->bucket === 'sent') {
                $successful = (int) $count->accepted;
            }
        }
        $summary['total'] = array_sum($summary);
        $traffic = $this->traffic($records, $filters['traffic_keys'] ?? []) + compact('accepted', 'successful');

        $page = (clone $records)->when($filters['status'] ?? null, fn ($query, $status) => $query->where('bucket', $status))
            ->orderByDesc('created_at')->orderBy('kind')->orderByDesc('id')->simplePaginate(25);
        $accounts = DB::table('whatsapp_configs')->select('id', 'owner_id', 'phone_number_id')
            ->when($owner !== null, fn ($query) => $query->where('owner_id', $owner),
                fn ($query) => $query->whereIn('owner_id', (clone $scope)->select('owner_user_id')))
            ->orderBy('id')->get();
        $active = DB::table('broadcasts as b')
            ->whereNull('b.deleted_at')->whereIn('b.status', ['queued', 'sending'])
            ->when($owner !== null, fn ($query) => $query->where('b.owner_id', $owner),
                fn ($query) => $query->whereIn('b.owner_id', (clone $scope)->select('owner_user_id')))
            ->when($filters['account'] ?? null, fn ($query, $id) => $query->whereIn('b.owner_id',
                DB::table('whatsapp_configs')->select('owner_id')->where('id', $id)))
            ->select('b.id', 'b.name', 'b.total', 'b.sent', 'b.failed', 'b.owner_id')->orderByDesc('b.id')->limit(8)->get();
        if ($active->isNotEmpty()) {
            $remaining = DB::table('broadcast_recipients')->whereIn('broadcast_id', $active->pluck('id'))
                ->whereIn('status', ['pending', 'queued', 'processing'])
                ->select('broadcast_id')->selectRaw('COUNT(*) AS total')->groupBy('broadcast_id')->pluck('total', 'broadcast_id');
            foreach ($active as $campaign) {
                $campaign->processed = max(0, (int) $campaign->total - (int) ($remaining[$campaign->id] ?? 0));
            }
        }

        $perOrganization = $admin ? (clone $records)->select('owner_id', 'bucket')->selectRaw('COUNT(*) AS total')
            ->groupBy('owner_id', 'bucket')->get() : [];
        $queue = config('queue.connections.database.queue');
        $worker = $admin ? [
            'queue' => $queue,
            'heartbeat' => Cache::store('database')->get('queue-worker-heartbeat:database:'.$queue),
            'last_activity' => Cache::store('database')->get('message-queue-activity:database:'.$queue),
            'reserved_jobs' => DB::connection(config('queue.connections.database.connection'))
                ->table(config('queue.connections.database.table'))->where('queue', $queue)->whereNotNull('reserved_at')->count(),
        ] : null;

        return response()->json(compact('page', 'summary', 'organizations', 'accounts', 'active', 'perOrganization', 'worker', 'traffic'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function traffic(Builder $records, array $keys): array
    {
        $columns = ['kind', 'id', 'recipient', 'phone', 'bucket', 'status', 'error', 'provider_id', 'activity_at', 'attempts'];
        $ordered = (clone $records)->orderByDesc('activity_at')->orderBy('kind')->orderByDesc('id');
        $processing = (clone $ordered)->where('bucket', 'processing')->limit(12)->get($columns);
        $recent = (clone $ordered)->where(function (Builder $query): void {
            $query->whereIn('bucket', ['failed', 'cancelled'])
                ->orWhere(fn (Builder $sent) => $sent->where('bucket', 'sent')->whereNotNull('provider_id')->where('provider_id', '<>', ''));
        })->limit(20)->get($columns);
        $requested = collect();
        if ($keys) {
            $groups = collect($keys)->groupBy(fn (string $key) => explode(':', $key, 2)[0]);
            $requested = (clone $ordered)->where(function (Builder $query) use ($groups): void {
                foreach ($groups as $kind => $items) {
                    $ids = $items->map(fn (string $key) => explode(':', $key, 2)[1]);
                    $query->orWhere(fn (Builder $rows) => $rows->where('kind', $kind)->whereIn('id', $ids));
                }
            })->get($columns);
        }

        return compact('processing', 'recent', 'requested');
    }

    private function records(?int $owner, Builder $organizations, array $filters): Builder
    {
        $phoneId = DB::connection()->getQueryGrammar()->wrap('m.meta->phone_number_id');
        $source = DB::connection()->getQueryGrammar()->wrap('m.meta->source');
        $broadcasts = DB::table('broadcast_recipients as r')
            ->join('broadcasts as b', fn ($join) => $join->on('b.id', '=', 'r.broadcast_id')->on('b.owner_id', '=', 'r.owner_id'))
            ->leftJoin('contacts as c', fn ($join) => $join->on('c.id', '=', 'r.contact_id')->on('c.owner_id', '=', 'r.owner_id'))
            ->leftJoin('message_templates as t', fn ($join) => $join->on('t.id', '=', 'b.template_id')->on('t.owner_id', '=', 'r.owner_id'))
            ->leftJoin('messages as m', fn ($join) => $join->on('m.id', '=', 'r.message_id')->on('m.owner_id', '=', 'r.owner_id'))
            ->leftJoin('whatsapp_configs as w', fn ($join) => $join->on('w.owner_id', '=', 'r.owner_id')->on('w.phone_number_id', '=', DB::raw($phoneId)))
            ->where('b.status', '!=', 'draft')
            ->leftJoin('whatsapp_configs as planned', fn ($join) => $join->on('planned.owner_id', '=', 'r.owner_id')
                ->whereRaw('planned.id = (SELECT MAX(config.id) FROM whatsapp_configs AS config WHERE config.owner_id = r.owner_id)')
                ->whereNull('r.message_id')->whereIn('r.status', ['pending', 'queued']))
            ->selectRaw("'broadcast' AS kind, 'broadcast' AS source, r.id, r.owner_id, c.name AS recipient, COALESCE(NULLIF(c.phone, ''), c.phone_normalized) AS phone,
                b.name AS broadcast, t.name AS template, r.status, r.attempt_count AS attempts, b.scheduled_at,
                CASE WHEN r.status IN ('pending','queued','processing') THEN NULL ELSE COALESCE(r.sent_at, r.updated_at) END AS processed_at,
                r.error, r.created_at, r.updated_at AS activity_at, COALESCE(r.queue_connection_id, w.id, planned.id) AS account_id, m.message_id AS provider_id,
                m.content_text AS content, m.error_code, CASE WHEN r.status='failed' AND (r.message_id IS NULL OR (m.status='failed' AND m.message_id IS NULL))
                    AND b.deleted_at IS NULL AND b.status NOT IN ('cancelled','scheduled','paused') THEN 1 ELSE 0 END AS retryable,
                CASE WHEN r.status IN ('sent','delivered','read','replied') THEN 'sent'
                    WHEN r.status='skipped' THEN 'cancelled' WHEN r.status='failed' THEN 'failed'
                    WHEN r.status='processing' THEN 'processing' ELSE 'pending' END AS bucket");
        $messages = DB::table('messages as m')
            ->leftJoin('conversations as v', fn ($join) => $join->on('v.id', '=', 'm.conversation_id')->on('v.owner_id', '=', 'm.owner_id'))
            ->leftJoin('contacts as c', fn ($join) => $join->on('c.id', '=', 'v.contact_id')->on('c.owner_id', '=', 'm.owner_id'))
            ->leftJoin('whatsapp_configs as w', fn ($join) => $join->on('w.owner_id', '=', 'm.owner_id')->on('w.phone_number_id', '=', DB::raw($phoneId)))
            ->where('m.sender_type', '!=', 'customer')
            ->where(fn ($query) => $query->whereNotNull('m.queue_connection_id')
                ->orWhereIn('m.status', ['queued', 'cancelled'])
                ->orWhereJsonContains('m.meta->queue_managed', true))
            ->selectRaw("'message' AS kind, CASE WHEN $source = 'api_enquiry' THEN 'enquiry' WHEN $source = 'automation' THEN 'automation' ELSE 'inbox' END AS source,
                m.id, m.owner_id, c.name AS recipient, COALESCE(NULLIF(c.phone, ''), c.phone_normalized) AS phone, NULL AS broadcast, m.template_name AS template, m.status,
                m.queue_attempts AS attempts, NULL AS scheduled_at, m.queue_processed_at AS processed_at, m.error_details AS error,
                m.created_at, m.updated_at AS activity_at, COALESCE(m.queue_connection_id, w.id) AS account_id, m.message_id AS provider_id, m.content_text AS content, m.error_code,
                CASE WHEN m.status='failed' AND m.message_id IS NULL AND m.queue_retry_data IS NOT NULL THEN 1 ELSE 0 END AS retryable,
                CASE WHEN m.status IN ('sent','delivered','read','accepted') THEN 'sent'
                    WHEN m.status='sending' THEN 'processing' WHEN m.status IN ('failed','pending') THEN 'failed'
                    WHEN m.status='cancelled' THEN 'cancelled' ELSE 'pending' END AS bucket");



        foreach (['r' => $broadcasts, 'm' => $messages] as $alias => $query) {
            if ($owner !== null) {
                $query->where("$alias.owner_id", $owner);
            } else {
                $query->whereIn("$alias.owner_id", (clone $organizations)->select('owner_user_id'));
            }
        }
        $search = trim($filters['search'] ?? '');
        return DB::query()->fromSub($broadcasts->unionAll($messages), 'queue_records')
            ->when($filters['account'] ?? null, fn ($query, $id) => $query->where('account_id', (int) $id))
            ->when($filters['source'] ?? null, fn ($query, $value) => $query->where('source', $value))
            ->when($search !== '', function ($query) use ($search): void {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
                $query->where(fn ($match) => $match->whereRaw("recipient LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("broadcast LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("template LIKE ? ESCAPE '!'", [$pattern]));
            });
    }

    private function mutate(Request $request, BroadcastService $broadcasts, ?int $owner): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['cancel', 'retry'])],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.kind' => ['required', Rule::in(['broadcast', 'message'])],
            'items.*.id' => ['required', 'integer', 'min:1'],
        ]);
        abort_if($data['action'] === 'retry' && count($data['items']) !== 1, 422, 'Select one message to retry.');
        $cancel = $data['action'] === 'cancel';
        $targets = [];
        foreach ($data['items'] as $item) {
            $model = $item['kind'] === 'broadcast' ? BroadcastRecipient::query() : Message::query();
            $query = $model->withoutGlobalScope('account');
            $query = $owner !== null ? $query->where('owner_id', $owner) : $query->whereIn('owner_id', DB::table('organizations')->select('owner_user_id'));
            $record = $query->findOrFail($item['id']);
            if ($record instanceof Message) {
                abort_if($record->sender_type === 'customer' || ($record->queue_connection_id === null && $record->status !== 'queued'), 404);
            }
            $targets[$item['kind'].':'.$record->id] = $record;
        }

        $changed = 0;
        foreach (collect($targets)->groupBy('owner_id') as $ownerId => $records) {
            $changed += AccountContext::runFor((int) $ownerId, function () use ($records, $broadcasts, $cancel): int {
                if ($cancel) {
                    return $this->cancelRecords($records);
                }
                $record = $records->first();
                try {
                    return $record instanceof BroadcastRecipient
                        ? ($record->broadcast ? $broadcasts->retry($record->broadcast, 'failed', $record->id) : 0)
                        : $this->retryMessage($record);
                } catch (MessagingException $error) {
                    abort(422, $error->getMessage());
                }
            });
        }

        return response()->json(['changed' => $changed], $changed ? 200 : 409);
    }

    private function cancelRecords(Collection $records): int
    {
        return DB::transaction(function () use ($records): int {
            $recipients = [];
            $messages = [];
            $owner = $this->workspace();
            $groups = $records->filter(fn ($record) => $record instanceof BroadcastRecipient)->groupBy('broadcast_id')->sortKeys();
            foreach ($groups as $broadcastId => $group) {
                $broadcast = \App\Models\Broadcast::query()->lockForUpdate()->find($broadcastId);
                if (! $broadcast) {
                    continue;
                }
                $ids = $broadcast->recipients()->whereIn('id', $group->pluck('id'))
                    ->whereIn('status', ['pending', 'queued'])->pluck('id');
                $broadcast->recipients()->whereIn('id', $ids)->update([
                    'status' => 'skipped', 'error' => 'Cancelled before processing.', 'updated_at' => now(),
                ]);
                EnquiryApiLog::whereIn('broadcast_recipient_id', $ids)->whereNull('whatsapp_message_id')
                    ->update(['status' => 'cancelled', 'status_at' => now()]);
                $recipients = array_merge($recipients, $ids->map(fn ($id) => (int) $id)->all());
                app(BroadcastService::class)->settleQueue($broadcast);
            }
            foreach ($records->filter(fn ($record) => $record instanceof Message)->sortBy('id') as $record) {
                if (Message::whereKey($record->id)->where('status', 'queued')->update([
                    'status' => 'cancelled', 'queue_processed_at' => now(), 'queue_retry_data' => null,
                    'error_details' => 'Cancelled before processing.',
                ])) {
                    EnquiryApiLog::where('message_id', $record->id)->where('source', 'enquiry')
                        ->update(['status' => 'cancelled', 'status_at' => now()]);
                    $messages[] = (int) $record->id;
                }
            }
            if ($recipients || $messages) {
                MessageQueueJobs::remove($owner, recipients: $recipients, messages: $messages);
                DB::afterCommit(fn () => \App\Support\InboxResponseCache::invalidate($owner));
                MessageQueueJobs::changed($owner, recipients: [
                    ...array_map(fn (int $id) => ['kind' => 'broadcast', 'id' => $id, 'status' => 'skipped'], $recipients),
                    ...array_map(fn (int $id) => ['kind' => 'message', 'id' => $id, 'status' => 'cancelled'], $messages),
                ]);
            }

            return count($recipients) + count($messages);
        }, 3);
    }

    private function retryMessage(Message $record): int
    {
        return DB::transaction(function () use ($record): int {
            $message = Message::query()->lockForUpdate()->findOrFail($record->id);
            if ($message->status !== 'failed' || $message->message_id || ! $message->queue_retry_data) {
                return 0;
            }
            $retry = $message->queue_retry_data;
            $message->forceFill([
                'status' => 'queued', 'queue_processed_at' => null,
                'error_code' => null, 'error_title' => null, 'error_details' => null,
            ])->save();
            EnquiryApiLog::where('message_id', $message->id)->where('source', 'enquiry')
                ->update(['status' => 'queued', 'status_at' => now(), 'error_code' => null, 'error_reason' => null]);
            app(Dispatcher::class)->dispatch((new SendInboxMessage(
                $message->id, $message->owner_id, $message->queue_connection_id,
                $retry['template_id'], $retry['phone'], $retry['data'], null,
            ))->onConnection('database')->beforeCommit());
            MessageQueueJobs::changed((int) $message->owner_id);

            return 1;
        }, 3);
    }
}

