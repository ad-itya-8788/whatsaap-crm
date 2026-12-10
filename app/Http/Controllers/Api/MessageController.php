<?php

// Ye chat history load karna, message send ya delete karna, reactions aur attachments kholna handle karta hai.

namespace App\Http\Controllers\Api;

use App\Exceptions\MetaApiException;
use App\Exceptions\MessagingException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReactMessageRequest;
use App\Http\Requests\SendMessageRequest;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\WhatsappConfig;
use App\Services\InboundMediaMirror;
use App\Services\MessagingService;
use App\Services\MetaCloudApiService;
use App\Services\RealtimeBroadcaster;
use App\Support\AccountContext;
use App\Support\InboxResponseCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MessageController extends Controller
{
    // Message actions ke dependencies leta hai.
    public function __construct(
        private MessagingService $messaging,
        private MetaCloudApiService $meta,
        private RealtimeBroadcaster $realtime,
    ) {}

    // Selected chat ki message history fetch karta hai.
    public function index(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $perPage = min(max($request->integer('per_page', 50), 1), 100);
            $search = $request->string('search')->toString();

            $query = $conversation->messages()
                ->with([
                    'replyTo:id,content_text,sender_type,content_type,filename',
                    'template:id,owner_id,name,language,body_text',
                    'reactions:id,message_id,actor_type,actor_id,emoji,created_at',
                ])
                ->orderByDesc('id');

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    try {
                        $q->where('content_text', 'like', "%{$search}%")
                                ->orWhere('filename', 'like', "%{$search}%")
                                ->orWhere('template_name', 'like', "%{$search}%");
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });
            }

            $load = function () use ($query, $perPage): array {
                $watermark = now()->toISOString();
                return $query->cursorPaginate($perPage)->toArray() + ['server_time' => $watermark];
            };
            $ownerId = AccountContext::currentOwnerId();
            if ($ownerId === null || app()->runningUnitTests() || $search !== '' || $request->filled('cursor') || $perPage !== 50
                || $request->boolean('refresh')) {
                return response()->json($load());
            }

            return response()->json(InboxResponseCache::remember($ownerId, 'thread:'.$conversation->id, $load));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected chat mein naya message bhejta hai.
    public function store(SendMessageRequest $request, Conversation $conversation): JsonResponse
    {
        try {
            $startedAt = hrtime(true);
            $timings = [];
            $record = static function (string $stage) use (&$startedAt, &$timings): void {
                $finishedAt = hrtime(true);
                $timings[] = $stage.';dur='.number_format(($finishedAt - $startedAt) / 1_000_000, 2, '.', '');
                $startedAt = $finishedAt;
            };
            try {
                $message = $this->messaging->send($conversation, $request->validated(), $request->user()->id, recordStage: $record, manualReply: true);
            } catch (MessagingException $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                return response()->json([
                    'message' => $e->getMessage(),
                    'data' => $e->failedMessage,
                ], $e->status)->header('Server-Timing', implode(', ', $timings));
            }

            return response()->json($message, $message->status === 'queued' ? 202 : ($message->wasRecentlyCreated ? 201 : 200))
                ->header('Server-Timing', implode(', ', $timings));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected message delete karta hai.
    public function destroy(Message $message, InboundMediaMirror $mediaMirror): JsonResponse
    {
        try {
            $result = DB::transaction(function () use ($message) {
                $conversation = Conversation::query()
                    ->whereKey($message->conversation_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $message = $conversation->messages()
                    ->whereKey($message->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $mediaMessageId = ($message->media_url || $message->media_type)
                    ? $message->id
                    : null;
                $message->delete();

                $latest = $conversation->messages()->orderByDesc('id')->first([
                    'content_text',
                    'content_type',
                    'template_name',
                    'provider_timestamp',
                    'created_at',
                ]);
                $preview = $latest
                    ? Str::limit($latest->content_text ?: $latest->template_name ?: $latest->content_type, 500, '')
                    : null;

                $conversation->forceFill([
                    'last_message_text' => $preview,
                    'last_message_at' => $latest?->provider_timestamp ?? $latest?->created_at
                        ?? ($conversation->isTemplateOnly() ? $conversation->last_message_at : null),
                ])->save();

                return ['media_message_id' => $mediaMessageId, 'conversation' => $conversation];
            });

            if ($result['media_message_id'] !== null) {
                $mediaMirror->deleteByMessageId($result['media_message_id']);
            }

            $this->realtime->messageDeleted($message, $result['conversation']);

            return response()->json(['ok' => true]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected message par reaction update karta hai.
    public function react(ReactMessageRequest $request, Message $message): JsonResponse
    {
        try {
            $message->loadMissing('conversation.contact');
            $contact = $message->conversation?->contact;
            $phone = $contact?->phone_normalized ?: $contact?->phone;
            $emoji = trim((string) $request->input('emoji'));

            if (! $message->message_id) {
                return response()->json(['message' => 'This message cannot be reacted to yet.'], 422);
            }
            if (! $phone) {
                return response()->json(['message' => 'This contact has no WhatsApp phone number.'], 422);
            }

            $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->first();
            if (! $config || $config->status !== 'connected' || ! $config->access_token || ! $config->phone_number_id) {
                return response()->json(['message' => 'WhatsApp is not configured.'], 422);
            }

            try {
                $this->meta->sendMessage($config, $phone, [
                    'type' => 'reaction',
                    'reaction' => [
                        'message_id' => (string) $message->message_id,
                        'emoji' => $emoji,
                    ],
                ]);
            } catch (MetaApiException $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                return response()->json(['message' => 'WhatsApp could not save this reaction: '.$e->getMessage()], min(max($e->httpStatus, 400), 599));
            }

            DB::transaction(function () use ($message, $request, $emoji) {
                Message::query()->whereKey($message->id)->lockForUpdate()->firstOrFail();
                $message->reactions()->where('actor_type', 'agent')->delete();
                if ($emoji !== '') {
                    $message->reactions()->create([
                        'actor_type' => 'agent',
                        'actor_id' => $request->user()->id,
                        'emoji' => $emoji,
                    ]);
                }
            });

            $this->realtime->messageUpdated($message->fresh());

            return response()->json([
                'reactions' => $message->reactions()->get()
                    ->each(fn (MessageReaction $reaction) => $reaction->setAttribute('conversation_id', $message->conversation_id)),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Authorized message attachment access karwata hai.
    public function media(Message $message, InboundMediaMirror $mediaMirror): StreamedResponse|JsonResponse
    {
        try {
            $mediaId = (string) $message->media_url;
            $type = match (true) {
                str_starts_with((string) $message->media_type, 'image/') => 'image',
                str_starts_with((string) $message->media_type, 'video/') => 'video',
                str_starts_with((string) $message->media_type, 'audio/') => 'audio',
                in_array($message->content_type, ['image', 'video', 'audio', 'document'], true) => $message->content_type,
                default => 'document',
            };

            $asset = $mediaMirror->read($message);
            if ($asset === null) {
                if (! ctype_digit($mediaId)) {
                    return response()->json(['message' => 'Attachment not found.'], 404);
                }

                $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->first();
                $phoneNumberId = data_get($message->meta, 'phone_number_id');
                if (! $config || ($phoneNumberId && (string) $config->phone_number_id !== (string) $phoneNumberId)) {
                    return response()->json(['message' => 'WhatsApp credentials for this attachment are unavailable.'], 422);
                }

                try {
                    $asset = $this->meta->downloadMessageMedia($config, $mediaId, $type);
                } catch (MetaApiException $e) {
                    \App\Support\BackendExceptionLog::write($e, __METHOD__);
                    if (in_array($e->httpStatus, [401, 403], true)) {
                        return response()->json(['message' => 'WhatsApp could not authorize this attachment download.'], 502);
                    }

                    return response()->json(['message' => $e->getMessage()], min(max($e->httpStatus, 400), 599));
                } catch (\RuntimeException $e) {
                    \App\Support\BackendExceptionLog::write($e, __METHOD__);
                    return response()->json(['message' => $e->getMessage()], 422);
                }
            }

            $filename = basename($message->filename ?: 'whatsapp-attachment');
            $filename = preg_replace('/[\r\n"\\\\]/', '_', $filename);
            $mimeType = strtolower(trim(explode(';', (string) ($asset['mime_type'] ?? ''), 2)[0]));
            $previewable = in_array($mimeType, [
                'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif',
                'application/pdf', 'text/plain', 'text/csv',
            ], true) || str_starts_with($mimeType, 'audio/') || str_starts_with($mimeType, 'video/');
            $disposition = $previewable ? 'inline' : 'attachment';
            if (! $previewable) {
                // Provider and stored MIME metadata can originate from an uploaded file.
                $mimeType = 'application/octet-stream';
            }

            $body = $asset['body'];

            return response()->stream(static function () use ($body): void {
                try {
                    try {
                        while (! $body->eof()) {
                            echo $body->read(8192);
                        }
                    } finally {
                        $body->close();
                    }
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            }, 200, [
                'Content-Type' => $mimeType,
                'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
