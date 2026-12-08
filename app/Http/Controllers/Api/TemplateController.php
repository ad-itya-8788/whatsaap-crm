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
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Models\WhatsappConfig;
use App\Services\MessagingService;
use App\Services\MetaCloudApiService;
use App\Services\TemplateHeaderMediaService;
use App\Services\TemplateLifecycleService;
use App\Support\AccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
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
    public function index(): JsonResponse
    {
        try {
            return response()->json(MessageTemplate::orderByDesc('updated_at')->get());
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Template bhejne ke liye contacts fetch karta hai.
    public function contacts(Request $request): JsonResponse
    {
        try {
            return response()->json(\App\Models\Contact::query()
                ->when(! $request->user()->isOwner(), fn ($contacts) => $contacts
                    ->whereDoesntHave('conversations')
                    ->orWhereHas('conversations', fn ($conversation) => $conversation->where('assigned_agent_id', $request->user()->id)))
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
            $data = $request->validated();
            $data['status'] = 'DRAFT';
            $this->mapHeader($data);

            return response()->json(MessageTemplate::create($data), 201);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected WhatsApp template update karta hai.
    public function update(StoreTemplateRequest $request, MessageTemplate $message_template): JsonResponse
    {
        try {
            if ($this->isApproved($message_template)) {
                return response()->json(['message' => 'Approved templates cannot be edited locally. Sync or create a new version in Meta.'], 422);
            }

            $data = $request->validated();
            $this->mapHeader($data);
            $message_template->update($data);

            return response()->json($message_template);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected WhatsApp template delete karta hai.
    public function destroy(MessageTemplate $message_template): Response
    {
        try {
            $previewPath = $message_template->header_preview_path;
            $version = $message_template->header_media_version;
            $message_template->delete();

            $disk = Storage::disk(TemplateHeaderMediaService::diskName());
            if ($version) {
                $disk->delete(TemplateHeaderMediaService::objectPath($message_template->id, $version));
            }
            if ($previewPath && $disk->exists($previewPath) && ! $disk->delete($previewPath)) {
                throw new RuntimeException('The template was deleted, but its preview image could not be removed.');
            }

            return response()->noContent();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Template ko Meta approval ke liye submit karta hai.
    public function submit(MessageTemplate $message_template): JsonResponse
    {
        try {
            $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->first();
            if (! $config || ! $config->waba_id || ! $config->access_token || $config->status !== 'connected') {
                return response()->json(['message' => 'Connect WhatsApp with a WABA ID before submitting templates.'], 422);
            }

            try {
                $response = $this->meta->createTemplate($config, $this->metaPayload($message_template));
            } catch (\Throwable $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                $error = $e instanceof MetaApiException ? $e->getMessage() : 'WhatsApp could not submit the template.';
                $message_template->update([
                    'submission_error' => $error,
                    'last_submitted_at' => now(),
                ]);

                return response()->json(['message' => $error], 422);
            }

            $status = TemplateLifecycleService::status($response['status'] ?? '') ?? 'PENDING';
            $message_template->update([
                'meta_template_id' => $response['id'] ?? $message_template->meta_template_id,
                'status' => $status,
                'submission_error' => null,
                'rejection_reason' => null,
                'last_submitted_at' => now(),
            ]);

            return response()->json($message_template);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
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

            try {
                $items = $this->meta->fetchTemplates($config);
            } catch (\Throwable $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                return response()->json([
                    'message' => $e instanceof MetaApiException ? $e->getMessage() : 'WhatsApp could not load templates.',
                ], 422);
            }

            $count = DB::transaction(function () use ($config, $items) {
                $count = 0;
                foreach ($items as $item) {
                    if ($this->lifecycle->syncRemoteItem($config, $item)) {
                        $count++;
                    }
                }

                return $count;
            });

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
                    'content_text' => $this->renderTemplateBody((string) $message_template->body_text, $variables),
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
                ], $request->user()->id, $message_template);
            } catch (MessagingException $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                return response()->json([
                    'message' => $e->getMessage(),
                    'data' => $e->failedMessage,
                ], $e->status);
            }

            return response()->json($message, $message->wasRecentlyCreated ? 201 : 200);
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

    // Template body mein variables ke values lagata hai.
    private function renderTemplateBody(string $body, array $variables): string
    {
        try {
            $isList = array_is_list($variables);

            return preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', function (array $matches) use ($variables, $isList): string {
                try {
                    $number = (int) $matches[1];
                    $key = $isList ? $number - 1 : $number;

                    return array_key_exists($key, $variables)
                        ? (string) $variables[$key]
                        : $matches[0];
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            }, $body);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Header details ko template components mein map karta hai.
    private function mapHeader(array &$data): void
    {
        try {
            if (array_key_exists('header_data', $data)) {
                $header = $data['header_data'];
                $data['header_type'] = $header['type'] ?? null;
                $data['header_content'] = $header['text'] ?? null;
                $data['header_handle'] = $header['handle'] ?? null;
                unset($data['header_data']);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Meta request ke liye template payload banata hai.
    private function metaPayload(MessageTemplate $template): array
    {
        try {
            $body = ['type' => 'BODY', 'text' => $template->body_text];
            if (! empty($template->sample_values)) {
                $body['example'] = ['body_text' => array_values($template->sample_values)];
            }
            $components = [$body];

            if ($template->header_type) {
                $header = [
                    'type' => 'HEADER',
                    'format' => strtoupper($template->header_type),
                ];
                if (strtoupper($template->header_type) === 'TEXT') {
                    $header['text'] = $template->header_content;
                } elseif ($template->header_handle) {
                    $header['example'] = ['header_handle' => [$template->header_handle]];
                }
                $components[] = $header;
            }
            if ($template->footer_text) {
                $components[] = ['type' => 'FOOTER', 'text' => $template->footer_text];
            }
            if (! empty($template->buttons)) {
                $components[] = [
                    'type' => 'BUTTONS',
                    'buttons' => array_map(
                        fn ($text) => ['type' => 'QUICK_REPLY', 'text' => $text],
                        array_values($template->buttons),
                    ),
                ];
            }

            return [
                'name' => $template->name,
                'category' => $template->category,
                'language' => $template->language,
                'components' => $components,
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
