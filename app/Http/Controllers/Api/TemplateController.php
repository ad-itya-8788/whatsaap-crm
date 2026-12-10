<?php

// Ye WhatsApp templates, header media, previews, Meta approval aur sync, aur contacts ko template bhejna handle karta hai.

namespace App\Http\Controllers\Api;

use App\Exceptions\MessagingException;
use App\Exceptions\MetaApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveTemplateHeaderMediaRequest;
use App\Http\Requests\SendTemplateRequest;
use App\Http\Requests\StoreTemplateRequest;
use App\Http\Requests\UploadTemplateMediaRequest;
use App\Http\Requests\UploadTemplatePreviewRequest;
use App\Models\Broadcast;
use App\Models\Conversation;
use App\Models\EnquiryTemplateMapping;
use App\Models\MessageTemplate;
use App\Models\WhatsappConfig;
use App\Services\MessagingService;
use App\Services\MetaCloudApiService;
use App\Services\TemplateHeaderMediaService;
use App\Services\TemplateApprovalPayload;
use App\Services\TemplateSendBuilder;
use App\Services\TemplateLifecycleService;
use App\Support\AccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class TemplateController extends Controller
{
    // Template actions ke dependencies leta hai.
    public function __construct(
        private MetaCloudApiService $meta,
        private MessagingService $messaging,
        private TemplateHeaderMediaService $headerMedia,
        private TemplateLifecycleService $lifecycle,
    ) {}

    // Workspace ke WhatsApp templates fetch karta hai.
    public function index(Request $request): JsonResponse
    {
        try {
            $query = MessageTemplate::query();
            if ($request->has('status_ids')) {
                $ids = $request->validate([
                    'status_ids' => ['required', 'array', 'max:100'],
                    'status_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
                ])['status_ids'];

                return response()->json([
                    'data' => $query->whereKey(array_map('intval', $ids))->toBase()->get([
                        'id', 'status', 'meta_template_id', 'rejection_reason', 'quality_score', 'submission_error', 'updated_at',
                    ]),
                ])->header('Cache-Control', 'private, no-store');
            }
            if ($request->boolean('approved_only')) {
                $query->approved();
            }
            if (! $request->filled('per_page')) {
                return response()->json($query->latest('updated_at')->orderByDesc('id')->get());
            }

            $input = $request->validate([
                'per_page' => ['required', 'integer', 'between:1,100'],
                'search' => ['nullable', 'string', 'max:255'],
                'category' => ['nullable', 'string', 'max:50'],
                'language' => ['nullable', 'string', 'max:16'],
                'status' => ['nullable', 'string', 'max:50'],
                'view' => ['nullable', 'in:card'],
            ]);
            $meta = [];
            if (! $request->filled('cursor') && ! $request->boolean('approved_only')) {
                $facets = (clone $query)->select('status', 'language', 'category')
                    ->selectRaw('COUNT(*) as total')->groupBy('status', 'language', 'category')->get();
                $meta = [
                    'summary' => $this->templateCounts($facets),
                    'languages' => $facets->pluck('language')->filter()->unique()->values(),
                    'categories' => $facets->pluck('category')->filter()->unique()->values(),
                ];
            }

            if (filled($input['search'] ?? null)) {
                $term = '%'.$this->escapeLike($input['search']).'%';
                $query->where(fn ($rows) => $rows->whereRaw("name LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("body_text LIKE ? ESCAPE '!'", [$term]));
            }
            foreach (['category', 'language'] as $field) {
                if (filled($input[$field] ?? null)) {
                    $query->where($field, $input[$field]);
                }
            }
            if ($meta) {
                $meta['tabs'] = $this->templateCounts((clone $query)->select('status')
                    ->selectRaw('COUNT(*) as total')->groupBy('status')->get());
            }
            if ($status = $input['status'] ?? null) {
                $query->whereIn('status', match ($status) {
                    'PENDING' => self::PENDING_STATUSES,
                    'REJECTED' => self::REJECTED_STATUSES,
                    default => [$status],
                });
            }

            if (($input['view'] ?? null) === 'card') {
                $query->select([
                    'id', 'name', 'category', 'language', 'status', 'meta_template_id', 'rejection_reason',
                    'quality_score', 'submission_error', 'updated_at', 'last_synced_at', 'header_type',
                    'header_content', 'header_media_url', 'header_preview_path', 'header_media_type',
                    'header_media_filename', 'header_media_mime', 'header_media_version', 'footer_text',
                    'buttons', 'sample_values',
                ])->selectRaw('SUBSTR(body_text, 1, 512) AS body_text, 1 AS card_preview');
            }

            return response()->json($query->latest('updated_at')->orderByDesc('id')
                ->cursorPaginate($input['per_page'])->toArray() + ['facets' => $meta]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private const PENDING_STATUSES = ['PENDING', 'IN_REVIEW', 'PENDING_REVIEW', 'PENDING_DELETION', 'PENDING_DELETE'];
    private const REJECTED_STATUSES = ['REJECTED', 'DISAPPROVED'];

    private function escapeLike(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    private function templateCounts(iterable $rows): array
    {
        $counts = ['total' => 0, 'approved' => 0, 'pending' => 0, 'rejected' => 0];
        foreach ($rows as $row) {
            $counts['total'] += (int) $row->total;
            $group = match (true) {
                $row->status === 'APPROVED' => 'approved',
                in_array($row->status, self::PENDING_STATUSES, true) => 'pending',
                in_array($row->status, self::REJECTED_STATUSES, true) => 'rejected',
                default => null,
            };
            if ($group) {
                $counts[$group] += (int) $row->total;
            }
        }

        return $counts;
    }

    public function show(Request $request, MessageTemplate $message_template): JsonResponse
    {
        $payload = $message_template->toArray();
        if ($request->boolean('revision')) {
            $base = preg_replace('/_v\d+$/', '', $message_template->name) ?: 'template';
            $prefix = rtrim(substr($base, 0, 247), '_');
            $names = MessageTemplate::query()->whereRaw("name LIKE ? ESCAPE '!'", [$this->escapeLike($prefix).'%'])
                ->pluck('name')->mapWithKeys(fn ($name) => [strtolower($name) => true]);
            $version = 2;
            do {
                $suffix = '_v'.$version++;
                $candidate = substr($base, 0, 255 - strlen($suffix)).$suffix;
            } while ($names->has(strtolower($candidate)));
            $payload['revision_name'] = $candidate;
        }

        return response()->json($payload);
    }

    // Template bhejne ke liye contacts fetch karta hai.
    public function contacts(Request $request): JsonResponse
    {
        try {
            return response()->json(\App\Models\Contact::query()
                ->when(! $request->user()->isOwner(), fn ($contacts) => $contacts->where(fn ($visible) => $visible
                    ->whereDoesntHave('conversations')
                    ->orWhereHas('conversations', fn ($conversation) => $conversation->inboxKind()
                        ->where('assigned_agent_id', $request->user()->id))))
                ->orderBy('name')->limit(100)->get(['id', 'name', 'phone']));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Template header media upload karta hai.
    public function uploadMedia(UploadTemplateMediaRequest $request): JsonResponse
    {
        try {
            $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->first();
            if (! $config || ! $config->access_token || $config->status !== 'connected') {
                return response()->json(['message' => 'Connect WhatsApp before uploading template media.'], 422);
            }

            try {
                $handle = $this->meta->uploadTemplateHeader($config, $request->file('file'));
            } catch (MetaApiException $failure) {
                $details = $failure->templateError();
                return response()->json([
                    'message' => $details['user_message'] ?? $details['message'] ?? 'Meta could not upload the approval sample.',
                    'meta_error' => $details,
                ], 422);
            } catch (\RuntimeException $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return response()->json(['handle' => $handle]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Preview ke liye media upload karta hai.
    public function uploadPreview(UploadTemplatePreviewRequest $request, MessageTemplate $message_template): JsonResponse
    {
        try {
            abort_unless(strtoupper((string) $message_template->header_type) === 'IMAGE', 422, 'Only image templates can have an image preview.');

            $disk = Storage::disk(TemplateHeaderMediaService::diskName());
            $path = $request->file('file')->storeAs(
                'workspaces/'.$message_template->owner_id.'/template-previews',
                Str::uuid().'.'.$request->file('file')->guessExtension(),
                ['disk' => TemplateHeaderMediaService::diskName(), 'visibility' => 'private'],
            );

            if (! $path) {
                throw new RuntimeException('Could not save the template preview image.');
            }

            $previousPath = $message_template->header_preview_path;

            try {
                $message_template->header_preview_path = $path;
                $message_template->save();
            } catch (Throwable $exception) {
                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                $disk->delete($path);
                throw $exception;
            }

            if ($previousPath && $disk->exists($previousPath) && ! $disk->delete($previousPath)) {
                throw new RuntimeException('The preview was saved, but the previous preview image could not be removed.');
            }

            return response()->json($message_template->fresh());
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Template ka header media save karta hai.
    public function saveHeaderMedia(SaveTemplateHeaderMediaRequest $request, MessageTemplate $message_template): JsonResponse
    {
        try {
            try {
                $template = $this->headerMedia->save($message_template, $request->file('file'), $request->validated('url'));
            } catch (MessagingException $exception) {
                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                return response()->json(['message' => $exception->getMessage()], $exception->status);
            }

            return response()->json($template);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Sample values se template preview banata hai.
    public function preview(Request $request, MessageTemplate $message_template): BinaryFileResponse|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        try {
            if (! $request->boolean('stored')) {
                abort_unless($message_template->mediaHeaderType() === 'image', 404);

                $disk = Storage::disk(TemplateHeaderMediaService::diskName());
                $path = $message_template->header_preview_path;
                if ($path && $disk->exists($path)) {
                    return $disk->response($path, headers: [
                        'Cache-Control' => 'private, no-store',
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
                }
            }

            abort_unless($message_template->hasStoredHeaderMedia(), 404);
            $path = tempnam(sys_get_temp_dir(), 'crm-template-');
            abort_if($path === false, 503, 'Could not open temporary storage for the header media.');

            try {
                fclose($this->headerMedia->openStoredFile($message_template, $path));
                clearstatcache(true, $path);
                $filename = basename(str_replace('\\', '/', $message_template->header_media_filename));

                return (new BinaryFileResponse($path, 200, [
                    'Content-Type' => $message_template->header_media_mime,
                    'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ], public: false, autoLastModified: false))
                    ->setContentDisposition('inline', $filename ?: 'attachment')
                    ->deleteFileAfterSend();
            } catch (Throwable $exception) {
                unlink($path);
                if ($exception instanceof MessagingException) {
                    abort($exception->status === 422 ? 404 : $exception->status);
                }

                throw $exception;
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Naya WhatsApp template save karta hai.
    public function store(StoreTemplateRequest $request): JsonResponse
    {
        try {
            $data = $request->attributesForTemplate($request->validated());
            $data['status'] = 'DRAFT';

            return response()->json(MessageTemplate::create($data), 201);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected WhatsApp template update karta hai.
    public function update(StoreTemplateRequest $request, MessageTemplate $message_template): JsonResponse
    {
        $lock = Cache::lock($this->mutationLockKey($message_template), 120);
        abort_unless($lock->get(), 409, 'A template change is already in progress.');

        try {
            $message_template->refresh();
            if (! $message_template->isEditableDraft()) {
                return response()->json(['message' => 'This template is managed by Meta. Create a revision to make changes.'], 422);
            }

            $data = $request->attributesForTemplate($request->validated());
            $message_template->update($data);

            return response()->json($message_template);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        } finally {
            $lock->release();
        }
    }

    // Selected WhatsApp template delete karta hai.
    public function destroy(MessageTemplate $message_template): Response
    {
        $lock = Cache::lock($this->mutationLockKey($message_template), 120);
        abort_unless($lock->get(), 409, 'A template change is already in progress.');

        try {
            $message_template->refresh();
            abort_unless($message_template->isEditableDraft(), 409, 'Only local drafts can be deleted here. Meta manages this template.');
            abort_if(EnquiryTemplateMapping::query()->where('message_template_id', $message_template->id)->exists()
                || Broadcast::query()->where('template_id', $message_template->id)->exists(),
                409, 'This template is used by an enquiry mapping or broadcast.');

            $previewPath = $message_template->header_preview_path;
            $version = $message_template->header_media_version;
            $message_template->delete();

            $disk = Storage::disk(TemplateHeaderMediaService::diskName());
            if ($version) {
                $disk->delete(TemplateHeaderMediaService::objectPath($message_template->id, $version));
            }
            if ($previewPath && ! $disk->delete($previewPath)) {
                \Illuminate\Support\Facades\Log::warning('whatsapp.template_preview_cleanup_failed', ['template_id' => $message_template->id]);
            }

            return response()->noContent();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        } finally {
            $lock->release();
        }
    }

    private function mutationLockKey(MessageTemplate $template): string
    {
        return 'template:submit:'.$template->owner_id.':'.$template->id;
    }

    // Template ko Meta approval ke liye submit karta hai.
    public function submit(MessageTemplate $message_template, TemplateApprovalPayload $approval): JsonResponse
    {
        $lock = Cache::lock($this->mutationLockKey($message_template), 120);
        if (! $lock->get()) {
            return response()->json(['message' => 'This template is already being submitted.'], 409);
        }

        try {
            $message_template->refresh();
            if (! $message_template->isEditableDraft()) {
                return response()->json(['message' => 'This template already has a Meta submission. Sync its status or create a revision.'], 422);
            }
            $payload = $approval->build($message_template);
            $config = WhatsappConfig::query()->latest('id')->first();
            if (! $config || ! $config->waba_id || ! $config->access_token || $config->status !== 'connected') {
                return response()->json(['message' => 'Connect WhatsApp with a WABA ID before submitting templates.'], 422);
            }

            try {
                $response = $this->meta->createTemplate($config, $payload);
                if (! is_scalar($response['id'] ?? null) || ! ctype_digit((string) $response['id'])) {
                    throw new MetaApiException('Meta did not confirm creation. Sync templates before retrying.', 502, true);
                }
            } catch (MetaApiException $failure) {
                $details = $failure->templateError();
                $error = $details['user_message'] ?: ($details['details'] ?: ($details['message'] ?: 'Meta could not submit the template.'));
                if ($message_template->mediaHeaderType() && preg_match('/handle|media|upload|expired/i', $error)) {
                    $error .= ' Upload a fresh approval sample for the header and save the draft before retrying.';
                }
                $message_template->update(['submission_error' => $error, 'last_submitted_at' => now()]);
                \Illuminate\Support\Facades\Log::warning('whatsapp.template_submit_failed', [
                    'template_id' => $message_template->id, 'owner_id' => $message_template->owner_id,
                ] + $details);

                return response()->json(['message' => $error, 'meta_error' => $details], $failure->acceptanceUnknown ? 502 : 422);
            } catch (\Illuminate\Http\Client\ConnectionException $failure) {
                \App\Support\BackendExceptionLog::write($failure, __METHOD__);
                $error = 'The submission could not be confirmed. Sync templates before retrying.';
                $message_template->update(['submission_error' => $error, 'last_submitted_at' => now()]);
                return response()->json(['message' => $error], 502);
            }

            $status = TemplateLifecycleService::status($response['status'] ?? '') ?? 'PENDING';
            $message_template->update([
                'meta_template_id' => (string) $response['id'],
                'status' => $status,
                'submission_error' => null,
                'rejection_reason' => $status === 'REJECTED'
                    ? (MetaApiException::safeTemplateText($response['rejected_reason'] ?? $response['rejection_reason'] ?? null)
                        ?: 'Meta rejected the submission. Sync to check the rejection reason.')
                    : null,
                'last_submitted_at' => now(),
            ]);

            return response()->json($message_template);
        } finally {
            $lock->release();
        }
    }

    // Meta se WhatsApp templates sync karta hai.
    public function sync(): JsonResponse
    {
        try {
            $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->first();
            if (! $config || ! $config->waba_id || ! $config->access_token) {
                return response()->json(['message' => 'WhatsApp is not configured with a WABA ID.'], 422);
            }

            $lock = Cache::lock('template-sync:'.$config->owner_id.':'.$config->id, 900);
            if (! $lock->get()) {
                return response()->json(['message' => 'Templates are already syncing. Try again after the current sync finishes.'], 409);
            }

            try {
                $items = $this->meta->fetchTemplates($config);
                $count = $this->lifecycle->syncRemoteItems($config, $items);
            } catch (\Throwable $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                $details = $e instanceof MetaApiException ? $e->templateError() : null;

                return response()->json([
                    'message' => ($details['user_message'] ?? $details['message'] ?? null) ?: 'WhatsApp could not load templates.',
                    'meta_error' => $details,
                ], 422);
            } finally {
                $lock->release();
            }

            return response()->json(['ok' => true, 'count' => $count]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected template contact ko bhejta hai.
    public function send(SendTemplateRequest $request, MessageTemplate $message_template): JsonResponse
    {
        try {
            if (! $this->isApproved($message_template)) {
                return response()->json(['message' => 'Only an approved template can be sent to a contact.'], 422);
            }

            $conversation = Conversation::firstOrCreate(
                ['contact_id' => $request->integer('contact_id')],
                ['owner_id' => AccountContext::currentOwnerId(), 'assigned_agent_id' => $request->user()->isOwner() ? null : $request->user()->id, 'status' => 'open'],
            );
            abort_unless($request->user()->isOwner() || (int) $conversation->assigned_agent_id === $request->user()->id, 404);

            $variables = $request->validated('variables') ?? [];
            try {
                $message = $this->messaging->send($conversation, [
                    'content_type' => 'template',
                    'content_text' => TemplateSendBuilder::renderText($message_template->body_text, $variables),
                    'template_name' => $message_template->name,
                    'template_language' => $message_template->language,
                    'template_params' => $variables,
                    'header_text' => $request->validated('header_text'),
                    'button_params' => $request->validated('button_params', []),
                    'header_media_type' => $message_template->header_type,
                    'header_media_file' => $request->file('header_file'),
                    'header_media_url' => $request->validated('header_media_url'),
                    'header_filename' => $request->validated('header_filename'),
                    'idempotency_key' => $request->validated('idempotency_key'),
                ], $request->user()->id, $message_template, queued: true);
            } catch (MessagingException $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                return response()->json([
                    'message' => $e->getMessage(),
                    'data' => $e->failedMessage,
                ], $e->status);
            }

            return response()->json($message, $message->status === 'queued' ? 202 : ($message->wasRecentlyCreated ? 201 : 200));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Template ka approval status check karta hai.
    private function isApproved(MessageTemplate $template): bool
    {
        try {
            return $template->isApproved();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

}
