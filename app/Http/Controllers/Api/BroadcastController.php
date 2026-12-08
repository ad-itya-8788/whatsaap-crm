<?php

// Ye broadcast banana, audience preview dekhna, send ya resume karna, failed recipients retry karna aur report export karna handle karta hai.

namespace App\Http\Controllers\Api;

use App\Exceptions\MessagingException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBroadcastRequest;
use App\Models\Broadcast;
use App\Models\MessageTemplate;
use App\Models\Tag;
use App\Services\BroadcastService;
use App\Support\CsvExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BroadcastController extends Controller
{
    // Broadcast actions ke dependencies leta hai.
    public function __construct(private BroadcastService $broadcasts) {}

    // Broadcasts page ki list fetch karta hai.
    public function index(Request $request): JsonResponse
    {
        try {
            $filters = $request->validate([
                'search' => ['nullable', 'string', 'max:120'],
                'status' => ['nullable', 'in:draft,scheduled,queued,sending,paused,stalled,sent,completed,completed_with_failures,failed,cancelled'],
                'template_id' => ['nullable', 'integer', 'min:1'],
                'date_from' => ['nullable', 'date_format:Y-m-d'],
                'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            ]);
            $search = trim($filters['search'] ?? '');
            $status = $filters['status'] ?? '';

            $query = Broadcast::query()
                ->with(['creator:id,name', 'template:id,name,language'])
                ->when($status !== '', fn ($broadcasts) => $broadcasts->where('status', $status))
                ->when(isset($filters['template_id']), fn ($broadcasts) => $broadcasts->where('template_id', $filters['template_id']))
                ->when(isset($filters['date_from']), fn ($broadcasts) => $broadcasts->whereDate('created_at', '>=', $filters['date_from']))
                ->when(isset($filters['date_to']), fn ($broadcasts) => $broadcasts->whereDate('created_at', '<=', $filters['date_to']))
                ->when($search !== '', function ($broadcasts) use ($search) {
                    $term = '%'.addcslashes($search, '\\%_').'%';
                    $broadcasts->where(fn ($matches) => $matches
                        ->where('name', 'like', $term)
                        ->orWhereHas('template', fn ($templates) => $templates->where('name', 'like', $term)));
                });

            $summary = Broadcast::query()->selectRaw(
                'COUNT(*) as total,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as scheduled,
                COALESCE(SUM(CASE WHEN status IN (?, ?, ?, ?) THEN 1 ELSE 0 END), 0) as running,
                COALESCE(SUM(CASE WHEN status IN (?, ?, ?) THEN 1 ELSE 0 END), 0) as completed,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as failed',
                ['scheduled', 'queued', 'sending', 'paused', 'stalled', 'sent', 'completed', 'completed_with_failures', 'failed']
            )->first();
            $summary = $summary?->toArray() ?? [
                'total' => 0,
                'scheduled' => 0,
                'running' => 0,
                'completed' => 0,
                'failed' => 0,
            ];
            $recipientTotals = Broadcast::query()->selectRaw(
                'COALESCE(SUM(total), 0) as recipients,
                COALESCE(SUM(delivered), 0) as delivered,
                COALESCE(SUM(`read`), 0) as read_count'
            )->first();
            $recipientCount = (int) ($recipientTotals?->recipients ?? 0);
            $summary['drafts'] = (int) Broadcast::query()->where('status', 'draft')->count();
            $summary['recipients'] = $recipientCount;
            $summary['delivery_rate'] = $recipientCount > 0
                ? (int) round(((int) ($recipientTotals?->delivered ?? 0) / $recipientCount) * 100)
                : 0;
            $summary['read_rate'] = $recipientCount > 0
                ? (int) round(((int) ($recipientTotals?->read_count ?? 0) / $recipientCount) * 100)
                : 0;

            $page = $query
                ->latest()
                ->paginate(min(max($request->integer('per_page', 50), 1), 100));
            $payload = $page->toArray();
            $payload['summary'] = $summary;

            return response()->json($payload);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Broadcast form ke options fetch karta hai.
    public function options(): JsonResponse
    {
        try {
            return response()->json([
                'templates' => MessageTemplate::query()
                    ->approved()
                    ->get(['id', 'name', 'category', 'status', 'language', 'header_type', 'header_content', 'body_text', 'footer_text', 'buttons', 'sample_values', 'header_media_url', 'header_media_type', 'header_media_filename'])
                    ->makeHidden(['header_media_url', 'header_media_filename']),
                'tags' => Tag::query()->orderBy('name')->get(['id', 'name']),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Audience validate karke sending preview deta hai.
    public function preview(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'audience' => ['required', 'array'],
                'audience.type' => ['required', 'in:all,tags,csv'],
                'audience.tag_ids' => ['nullable', 'array'],
                'audience.exclude_tag_ids' => ['nullable', 'array'],
                'audience.phones' => ['nullable', 'string'],
                'audience.csv_file' => ['nullable', 'file', 'mimes:txt,csv', 'max:10240'],
            ]);

            return response()->json($this->broadcasts->preview($this->audience($request, $data['audience'])));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // CSV audience ki rejected rows download karwata hai.
    public function rejectedRows(Request $request): StreamedResponse
    {
        try {
            $data = $request->validate([
                'audience' => ['required', 'array'],
                'audience.type' => ['required', 'in:csv'],
                'audience.phones' => ['nullable', 'string'],
                'audience.csv_file' => ['nullable', 'file', 'mimes:txt,csv', 'max:10240'],
            ]);
            $audience = $this->audience($request, $data['audience']);

            return response()->streamDownload(function () use ($audience): void {
                $handle = fopen('php://output', 'wb');
                if ($handle === false) {
                    throw new \RuntimeException('Unable to open the rejected-row export stream.');
                }
                try {
                    $this->broadcasts->writeRejectedRows($audience, $handle);
                } finally {
                    fclose($handle);
                }
            }, 'broadcast-rejected-rows.csv', ['Content-Type' => 'text/csv']);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Broadcast aur recipients save karta hai.
    public function store(StoreBroadcastRequest $request): JsonResponse
    {
        if ($request->boolean('send_now') || $request->filled('scheduled_at')) {
            abort_unless($request->user()->hasPermission('broadcasts', 'send'), 403);
        }

        try {
            try {
                $broadcast = $this->broadcasts->create([
                    'name' => $request->validated('name'),
                    'template_id' => $request->validated('template_id'),
                    'scheduled_at' => $request->validated('scheduled_at'),
                    'audience' => $this->audience($request, $request->validated('audience')),
                    'personalization' => $request->validated('personalization', []),
                ], $request->user()->id, $request->boolean('send_now') || $request->filled('scheduled_at'));
            } catch (MessagingException $exception) {
                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                return response()->json(['message' => $exception->getMessage()], $exception->status);
            }

            return response()->json($broadcast->load('template'), Response::HTTP_CREATED);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected broadcast ki details fetch karta hai.
    public function show(Request $request, Broadcast $broadcast): JsonResponse
    {
        try {
            $filters = $request->validate([
                'status' => ['nullable', 'in:pending,queued,processing,sent,delivered,read,replied,failed,skipped'],
                'search' => ['nullable', 'string', 'max:120'],
                'per_page' => ['nullable', 'integer', 'in:25,50,100'],
                'page' => ['nullable', 'integer', 'min:1'],
            ]);
            $status = $filters['status'] ?? '';
            $search = trim($filters['search'] ?? '');
            $perPage = (int) ($filters['per_page'] ?? 50);
            $recipients = $broadcast->recipients()
                ->with('contact:id,name,phone,phone_normalized')
                ->select([
                    'id', 'owner_id', 'broadcast_id', 'contact_id', 'message_id', 'status',
                    'error', 'provider_error', 'sent_at', 'attempt_count', 'processing_at', 'updated_at',
                ])
                ->when($status !== '', fn ($query) => $query->where('status', $status))
                ->when($search !== '', function ($query) use ($search) {
                    try {
                        $term = '%'.addcslashes($search, '\\%_').'%';
                        $query->whereHas('contact', fn ($contact) => $contact
                            ->where('name', 'like', $term)
                            ->orWhere('phone', 'like', $term)
                            ->orWhere('phone_normalized', 'like', $term));
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                })
                ->latest()
                ->paginate($perPage);

            return response()->json([
                'broadcast' => $broadcast->load(['creator:id,name', 'template'])
                    ->loadCount([
                        'recipients as pending' => fn ($query) => $query->whereIn('status', ['pending', 'queued']),
                        'recipients as processing' => fn ($query) => $query->where('status', 'processing'),
                    ]),
                'recipients' => $recipients,
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

        public function progress(Broadcast $broadcast): JsonResponse
        {
            try {
                $counts = $broadcast->recipients()
                    ->selectRaw('status, count(*) as total')
                    ->groupBy('status')
                    ->pluck('total', 'status');
                $total = (int) $broadcast->total;
                $pending = (int) ($counts['pending'] ?? 0);
                $queued = (int) ($counts['queued'] ?? 0);
                $processing = (int) ($counts['processing'] ?? 0);
                $failed = (int) ($counts['failed'] ?? 0);
                $skipped = (int) ($counts['skipped'] ?? 0);
                $terminal = (int) ($counts['sent'] ?? 0)
                    + (int) ($counts['delivered'] ?? 0)
                    + (int) ($counts['read'] ?? 0)
                    + (int) ($counts['replied'] ?? 0)
                    + $failed
                    + $skipped;
                $lastActivity = $broadcast->recipients()
                    ->whereNotIn('status', ['pending', 'queued'])
                    ->max('updated_at');
                $lastAccepted = $broadcast->recipients()->max('sent_at');
                $lastActivityAt = $lastActivity ? \Illuminate\Support\Carbon::parse($lastActivity) : null;
                $elapsedEnd = $broadcast->completed_at ?: now();
                $elapsedSeconds = $broadcast->started_at
                    ? max(0, $broadcast->started_at->diffInSeconds($elapsedEnd))
                    : 0;
                $processed = $terminal;
                $speed = $elapsedSeconds > 0 ? round($processed / $elapsedSeconds, 2) : 0;
                $remaining = $pending + $queued + $processing;
                $eta = $speed > 0 ? (int) ceil($remaining / $speed) : null;

                $connection = (string) config('queue.default');
                $workerStatus = $connection === 'sync' ? 'inline' : 'offline';
                $heartbeatAt = null;
                if ($connection !== 'sync') {
                    $queueNames = array_filter(array_map(
                        'trim',
                        explode(',', (string) config('queue.connections.'.$connection.'.queue', 'default')),
                    ));
                    try {
                        foreach ($queueNames as $queueName) {
                            $value = Cache::store('database')->get('queue-worker-heartbeat:'.$connection.':'.$queueName);
                            if ($value && (! $heartbeatAt || $value > $heartbeatAt)) {
                                $heartbeatAt = (int) $value;
                            }
                        }
                        if ($heartbeatAt && $heartbeatAt >= now()->subSeconds(20)->timestamp) {
                            $workerStatus = 'online';
                        }
                    } catch (\Throwable $heartbeatError) {
                        \App\Support\BackendExceptionLog::write($heartbeatError, __METHOD__);
                        Log::warning('broadcast.progress.heartbeat_unavailable', [
                            'broadcast_id' => $broadcast->id,
                            'exception_type' => $heartbeatError::class,
                        ]);
                        $workerStatus = 'unknown';
                    }
                }

                $displayStatus = $broadcast->status;
                $warning = $broadcast->last_error;
                $active = in_array($broadcast->status, ['queued', 'sending'], true);
                $staleSeconds = $lastActivityAt
                    ? now()->diffInSeconds($lastActivityAt)
                    : now()->diffInSeconds($broadcast->updated_at);
                if ($active && $remaining > 0 && $staleSeconds >= 120) {
                    $displayStatus = 'stalled';
                    if (! $warning) {
                        $warning = $workerStatus === 'offline'
                            ? 'No queue worker heartbeat was recorded in the last 20 seconds.'
                            : 'No recipient processing activity was recorded in the last 2 minutes.';
                    }
                }

                $activity = $broadcast->recipients()
                    ->with('contact:id,name,phone,phone_normalized')
                    ->whereNotIn('status', ['pending'])
                    ->latest('updated_at')
                    ->limit(10)
                    ->get([
                        'id', 'contact_id', 'status', 'error', 'attempt_count',
                        'processing_at', 'sent_at', 'updated_at',
                    ])
                    ->map(fn ($recipient): array => [
                        'id' => $recipient->id,
                        'name' => $recipient->contact?->name,
                        'phone' => $recipient->contact?->phone ?: $recipient->contact?->phone_normalized,
                        'status' => $recipient->status,
                        'attempt_count' => $recipient->attempt_count,
                        'error' => $recipient->error,
                        'updated_at' => $recipient->updated_at,
                    ]);

                return response()->json([
                    'status' => $displayStatus,
                    'counts' => [
                        'total' => $total,
                        'pending' => $pending + $queued,
                        'queued' => $queued,
                        'processing' => $processing,
                        'processed' => $processed,
                        'sent' => (int) ($counts['sent'] ?? 0) + (int) ($counts['delivered'] ?? 0) + (int) ($counts['read'] ?? 0) + (int) ($counts['replied'] ?? 0),
                        'delivered' => (int) ($counts['delivered'] ?? 0) + (int) ($counts['read'] ?? 0) + (int) ($counts['replied'] ?? 0),
                        'read' => (int) ($counts['read'] ?? 0) + (int) ($counts['replied'] ?? 0),
                        'replied' => (int) ($counts['replied'] ?? 0),
                        'failed' => $failed,
                        'skipped' => $skipped,
                    ],
                    'progress_percent' => $total > 0 ? round(($processed / $total) * 100, 1) : 0,
                    'elapsed_seconds' => $elapsedSeconds,
                    'messages_per_second' => $speed,
                    'eta_seconds' => $eta,
                    'last_processed_at' => $lastActivityAt,
                    'last_accepted_at' => $lastAccepted,
                    'worker' => ['status' => $workerStatus, 'heartbeat_at' => $heartbeatAt],
                    'warning' => $warning,
                    'activity' => $activity,
                ]);
            } catch (\Throwable $unexpectedError) {
                \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                throw $unexpectedError;
            }
        }
    // Broadcast ko sending ke liye queue karta hai.
    public function send(Request $request, Broadcast $broadcast): JsonResponse
    {
        try {
            try {
                $data = $request->validate(['opt_in_confirmed' => ['sometimes', 'accepted']]);
                $broadcast = $this->broadcasts->send($broadcast, (bool) ($data['opt_in_confirmed'] ?? false));
            } catch (MessagingException $exception) {
                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                return response()->json(['message' => $exception->getMessage()], $exception->status);
            }

            return response()->json($broadcast);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Broadcast ki sending resume karta hai.
    public function resume(Broadcast $broadcast): JsonResponse
    {
        try {
            return $this->retry($broadcast, 'failed');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

        public function pause(Broadcast $broadcast): JsonResponse
        {
            try {
                return response()->json(['paused' => $this->broadcasts->pause($broadcast)]);
            } catch (\Throwable $unexpectedError) {
                \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                throw $unexpectedError;
            }
        }

        public function resumeCampaign(Broadcast $broadcast): JsonResponse
        {
            try {
                return response()->json(['queued' => $this->broadcasts->resumeCampaign($broadcast)]);
            } catch (\Throwable $unexpectedError) {
                \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                throw $unexpectedError;
            }
        }

        public function cancel(Broadcast $broadcast): JsonResponse
        {
            try {
                return response()->json(['cancelled' => $this->broadcasts->cancel($broadcast)]);
            } catch (\Throwable $unexpectedError) {
                \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                throw $unexpectedError;
            }
        }

    // Pending recipients ko retry ke liye bhejta hai.
    public function retryPending(Broadcast $broadcast): JsonResponse
    {
        try {
            return $this->retry($broadcast, 'pending');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Eligible recipients ki sending retry karta hai.
    private function retry(Broadcast $broadcast, string $status): JsonResponse
    {
        try {
            try {
                return response()->json(['queued' => $this->broadcasts->retry($broadcast, $status)]);
            } catch (MessagingException $exception) {
                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                return response()->json(['message' => $exception->getMessage()], $exception->status);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected broadcast delete karta hai.
    public function destroy(Broadcast $broadcast): JsonResponse
    {
        try {
            $deleted = Broadcast::query()
                ->whereKey($broadcast->id)
                ->whereNotIn('status', ['queued', 'sending', 'paused', 'stalled'])
                ->delete();
            if (! $deleted) {
                return response()->json(['message' => 'Pause or cancel an active broadcast before deleting it.'], 409);
            }

            return response()->json(['ok' => true]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Broadcast ka data CSV mein export karta hai.
    public function export(Request $request, Broadcast $broadcast): StreamedResponse
    {
        try {
            $filters = $request->validate([
                'status' => ['nullable', 'in:pending,queued,processing,sent,delivered,read,replied,failed,skipped'],
                'search' => ['nullable', 'string', 'max:120'],
            ]);
            $status = $filters['status'] ?? '';
            $search = trim($filters['search'] ?? '');
            $filename = 'broadcast-'.$broadcast->id.'.csv';

            return response()->streamDownload(function () use ($broadcast, $status, $search) {
                try {
                    $handle = fopen('php://output', 'w');
                    CsvExport::writeRow($handle, ['Contact', 'Phone', 'Status', 'Attempt', 'Error', 'Sent at', 'Updated at']);

                    $broadcast->recipients()
                        ->with('contact:id,name,phone')
                        ->when($status !== '', fn ($query) => $query->where('status', $status))
                        ->when($search !== '', function ($query) use ($search): void {
                            $term = '%'.addcslashes($search, '\\%_').'%';
                            $query->whereHas('contact', fn ($contact) => $contact
                                ->where('name', 'like', $term)
                                ->orWhere('phone', 'like', $term)
                                ->orWhere('phone_normalized', 'like', $term));
                        })
                        ->orderBy('id')
                        ->each(function ($recipient) use ($handle) {
                            try {
                                CsvExport::writeRow($handle, [
                                    $recipient->contact?->name,
                                    $recipient->contact?->phone,
                                    $recipient->status,
                                    $recipient->attempt_count,
                                    $recipient->error,
                                    $recipient->sent_at?->toDateTimeString(),
                                    $recipient->updated_at?->toDateTimeString(),
                                ]);
                            } catch (\Throwable $unexpectedError) {
                                \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                                throw $unexpectedError;
                            }
                        });

                    fclose($handle);
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            }, $filename, ['Content-Type' => 'text/csv']);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Request se broadcast audience resolve karta hai.
    private function audience(Request $request, array $audience): array
    {
        try {
            if ($request->hasFile('audience.csv_file')) {
                $audience['csv_file'] = $request->file('audience.csv_file');
            }

            return $audience;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
