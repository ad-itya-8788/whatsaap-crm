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
use Symfony\Component\HttpFoundation\StreamedResponse;

class BroadcastController extends Controller
{
    public function __construct(private BroadcastService $broadcasts) {}

    public function index(Request $request): JsonResponse
    {
        try {
            $filters = $request->validate([
                'search' => ['nullable', 'string', 'max:120'],
                'status' => ['nullable', 'in:draft,scheduled,sending,sent,completed,completed_with_failures,failed'],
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
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as running,
                COALESCE(SUM(CASE WHEN status IN (?, ?, ?) THEN 1 ELSE 0 END), 0) as completed,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as failed',
                ['scheduled', 'sending', 'sent', 'completed', 'completed_with_failures', 'failed']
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

    public function preview(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'audience' => ['required', 'array'],
                'audience.type' => ['required', 'in:all,tags,csv'],
                'audience.tag_ids' => ['nullable', 'array'],
                'audience.exclude_tag_ids' => ['nullable', 'array'],
                'audience.phones' => ['nullable', 'string'],
                'audience.csv_file' => ['nullable', 'file', 'mimes:txt,csv', 'max:2048'],
            ]);

            return response()->json($this->broadcasts->preview($this->audience($request, $data['audience'])));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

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

    public function show(Request $request, Broadcast $broadcast): JsonResponse
    {
        try {
            $status = $request->string('status')->toString();
            $search = trim($request->string('search')->toString());
            $recipients = $broadcast->recipients()
                ->with('contact:id,name,phone,phone_normalized')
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
                ->paginate(min(max($request->integer('per_page', 50), 1), 100));

            return response()->json([
                'broadcast' => $broadcast->load(['creator:id,name', 'template'])
                    ->loadCount(['recipients as pending' => fn ($query) => $query->where('status', 'pending')->whereNull('message_id')]),
                'recipients' => $recipients,
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function send(Broadcast $broadcast): JsonResponse
    {
        try {
            try {
                $broadcast = $this->broadcasts->send($broadcast);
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

    public function resume(Broadcast $broadcast): JsonResponse
    {
        try {
            return $this->retry($broadcast, 'failed');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function retryPending(Broadcast $broadcast): JsonResponse
    {
        try {
            return $this->retry($broadcast, 'pending');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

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

    public function destroy(Broadcast $broadcast): JsonResponse
    {
        try {
            $deleted = Broadcast::query()->whereKey($broadcast->id)->where('status', '!=', 'sending')->delete();
            if (! $deleted) {
                return response()->json(['message' => 'A broadcast that is sending cannot be deleted.'], 409);
            }

            return response()->json(['ok' => true]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function export(Broadcast $broadcast): StreamedResponse
    {
        try {
            $filename = 'broadcast-'.$broadcast->id.'.csv';

            return response()->streamDownload(function () use ($broadcast) {
                try {
                    $handle = fopen('php://output', 'w');
                    CsvExport::writeRow($handle, ['Contact', 'Phone', 'Status', 'Error', 'Sent at']);

                    $broadcast->recipients()
                        ->with('contact:id,name,phone')
                        ->orderBy('id')
                        ->each(function ($recipient) use ($handle) {
                            try {
                                CsvExport::writeRow($handle, [
                                    $recipient->contact?->name,
                                    $recipient->contact?->phone,
                                    $recipient->status,
                                    $recipient->error,
                                    $recipient->sent_at?->toDateTimeString(),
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
