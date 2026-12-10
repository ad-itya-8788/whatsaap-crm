<?php

// Ye file WhatsApp messages bhejna aur local record manage karna ke liye hai.

namespace App\Services;

use App\Exceptions\MessagingException;
use App\Exceptions\MetaApiException;
use App\Jobs\SendInboxMessage;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\WhatsappConfig;
use App\Support\WhatsappMedia;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MessagingService
{
    public function __construct(
        private MetaCloudApiService $meta,
        private MessageStatusService $statuses,
        private TemplateSendBuilder $templateBuilder,
        private RealtimeBroadcaster $realtime,
        private TemplateHeaderMediaService $templateMedia,
    ) {}

    public function send(Conversation $conversation, array $data, ?int $senderId, ?MessageTemplate $template = null, ?WhatsappConfig $config = null, ?\Closure $recordStage = null, bool $queued = false, ?\Closure $submit = null, bool $manualReply = false): Message
    {
        $stagedPath = null;
        try {
            $ownerId = \App\Support\AccountContext::currentOwnerId();
            abort_unless($ownerId && (int) $conversation->owner_id === $ownerId, 404);
            abort_if($config && (int) $config->owner_id !== $ownerId, 404);
            abort_if($template && (int) $template->owner_id !== $ownerId, 404);

            $conversation->loadMissing('contact');

            $type = $data['content_type'] ?? 'text';
            $senderType = $data['sender_type'] ?? 'agent';
            if (! in_array($senderType, ['agent', 'bot', 'system'], true)) {
                $senderType = 'agent';
            }
            $file = $data['file'] ?? $data['header_file'] ?? $data['header_media_file'] ?? null;
            $enquiry = ($data['meta']['source'] ?? null) === 'api_enquiry';
            $fileMetadata = $file instanceof UploadedFile ? [
                'filename' => $file->getClientOriginalName(),
                'media_type' => $file->getMimeType(),
                'file_size' => $file->getSize(),
            ] : [];
            $fileHash = $file instanceof UploadedFile ? hash_file('sha256', $file->getRealPath()) : null;
            $idempotencyKey = ($data['idempotency_key'] ?? null) ?: (($queued || $manualReply) ? (string) Str::uuid() : null);
            $replyTo = null;
            if (! empty($data['reply_to_message_id'])) {
                $replyTo = Message::query()
                    ->where('id', $data['reply_to_message_id'])
                    ->where('conversation_id', $conversation->id)
                    ->first();

                if (! $replyTo) {
                    throw new MessagingException('The message you are replying to is not part of this conversation.', 422);
                }
            }
            $idempotencyHash = hash('sha256', json_encode([
                'conversation_id' => $conversation->id,
                'sender_id' => $senderId,
                'sender_type' => $senderType,
                'content_type' => $type,
                'content_text' => $data['content_text'] ?? null,
                'template_name' => $data['template_name'] ?? null,
                'template_params' => $data['template_params'] ?? [],
                'template_language' => $data['template_language'] ?? null,
                'header_text' => $data['header_text'] ?? null,
                ...isset($data['header_params']) ? ['header_params' => $data['header_params']] : [],
                'header_media_url' => $data['header_media_url'] ?? null,
                'header_filename' => $data['header_filename'] ?? null,
                'button_params' => $data['button_params'] ?? [],
                'interactive_payload' => $data['interactive_payload'] ?? null,
                'media_type' => $data['header_media_type'] ?? $type,
                'file_hash' => $fileHash,
                'reply_to_message_id' => $replyTo?->id,
                'interactive_reply_id' => $data['interactive_reply_id'] ?? null,
                'payload' => $data['payload'] ?? null,
            ], JSON_THROW_ON_ERROR));

            if ($idempotencyKey) {
                $existing = Message::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $this->replay($existing, $conversation, $idempotencyHash);
                }
            }

            $config ??= WhatsappConfig::query()->where('owner_id', $conversation->owner_id)->latest('id')->first();
            $phone = $conversation->contact?->phone_normalized ?: $conversation->contact?->phone;

            if (! $config || $config->status !== 'connected' || ! $config->access_token || ! $config->phone_number_id) {
                throw new MessagingException('WhatsApp is not configured. Connect it in WhatsApp settings before sending.');
            }

            if (! $phone) {
                throw new MessagingException('This contact has no WhatsApp phone number.');
            }

            $headerMedia = null;
            if ($type === 'template') {
                $template ??= MessageTemplate::query()->where('owner_id', $conversation->owner_id)->approved()
                    ->where('name', $data['template_name'] ?? '')
                    ->when($data['template_language'] ?? null, fn ($query, $language) => $query->where('language', $language))
                    ->first();
                if (! $template || ! $template->isApproved()) {
                    throw new MessagingException('Choose an approved template in the requested language.', 422);
                }

                $parameters = $data['template_params'] ?? [];
                if ($parameters && ! array_is_list($parameters) && ctype_digit((string) array_key_first($parameters))) {
                    ksort($parameters, SORT_NUMERIC);
                    $parameters = array_values($parameters);
                }
                $data['template_params'] = $parameters;
                $data['content_text'] ??= TemplateSendBuilder::renderText($template->body_text, $parameters);

                if ($queued) {
                    try {
                        $this->templateBuilder->validateParameters($template, [
                            'body' => $parameters,
                            'header_text' => $data['header_text'] ?? null,
                            'header_params' => $data['header_params'] ?? null,
                            'button_params' => $data['button_params'] ?? [],
                        ]);
                    } catch (\RuntimeException $failure) {
                        throw new MessagingException($failure->getMessage(), 422, errorCode: 'template_parameters_invalid');
                    }
                }

                $headerMedia = $queued ? null : ($enquiry
                    ? $this->templateMedia->resolveStored($template, $config)
                    : $this->resolveTemplateHeader($template, $config, $file, $data));
            }

            if ($type !== 'template') {
                $lastInbound = $conversation->last_inbound_at;
                if (! $lastInbound || $lastInbound->lt(now()->subHours(24))) {
                    throw new MessagingException('The 24-hour customer service window has closed. Send an approved template instead.');
                }
            }

            if ($queued) {
                $queueDatabase = config('queue.connections.database.connection') ?: DB::getDefaultConnection();
                if ($queueDatabase !== DB::getDefaultConnection()) {
                    throw new MessagingException('The inbox queue must use the CRM database.', 503);
                }
                if ($file instanceof UploadedFile) {
                    $stagedPath = Storage::disk('local')->putFile('outgoing-message-uploads', $file);
                    if (! $stagedPath) {
                        throw new MessagingException('The attachment could not be staged for sending.', 503);
                    }
                }
            }

            $recordStage?->__invoke('prepare');
            try {
                $message = DB::transaction(function () use ($conversation, $senderId, $senderType, $type, $data, $idempotencyKey, $idempotencyHash, $replyTo, $config, $fileMetadata, $queued, $stagedPath, $template, $phone, $manualReply) {
                    // Take the same conversation lock as the inbound webhook before inserting a message.
                    Conversation::forOwner((int) $conversation->owner_id)->lockForUpdate()->findOrFail($conversation->id, ['id']);

                    if (($queued || $manualReply) && $senderId && $senderType === 'agent') {
                        app(\App\Services\Automation\AutomationEngine::class)->humanReply($conversation, (int) $config->id);
                    }

                    $message = Message::create([
                        'owner_id' => $conversation->owner_id,
                        'conversation_id' => $conversation->id,
                        'sender_type' => $senderType,
                        'sender_id' => $senderId,
                        'ai_generated' => (bool) ($data['ai_generated'] ?? false),
                        'content_type' => $type,
                        'content_text' => $data['content_text'] ?? null,
                        'template_name' => $data['template_name'] ?? null,
                        'message_template_id' => $type === 'template' ? $template?->id : null,
                        'status' => $queued ? 'queued' : 'sending',
                        'reply_to_message_id' => $replyTo?->id,
                        'interactive_reply_id' => $data['interactive_reply_id'] ?? null,
                        'interactive_payload' => $data['interactive_payload'] ?? null,
                        'meta' => array_merge($data['meta'] ?? [], [
                            'phone_number_id' => (string) $config->phone_number_id,
                            ...$queued ? ['queue_managed' => true] : [],
                            ...isset($fileMetadata['file_size']) ? ['file_size' => $fileMetadata['file_size']] : [],
                        ]),
                        'filename' => $fileMetadata['filename'] ?? $data['filename'] ?? null,
                        'media_type' => $fileMetadata['media_type'] ?? null,
                        'idempotency_key' => $idempotencyKey,
                        'idempotency_hash' => $idempotencyKey ? $idempotencyHash : null,
                    ]);

                    $conversation->update([
                        'last_message_text' => ($data['content_text'] ?? '') ?: (($data['template_name'] ?? '') ?: ($fileMetadata['filename'] ?? $this->mediaLabel($type))),
                        'last_message_at' => now(),
                        'last_reply_at' => now(),
                    ]);

                    if ($queued) {
                        unset($data['file'], $data['header_file'], $data['header_media_file']);
                        $message->forceFill([
                            'queue_connection_id' => $config->id,
                            'queue_retry_data' => $stagedPath || ! empty($data['meta']['automation_session_id']) ? null : [
                                'phone' => $phone, 'template_id' => $template?->id, 'data' => $data,
                            ],
                        ])->saveQuietly();
                        MessageQueueJobs::changed((int) $message->owner_id);
                        app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch(
                            (new SendInboxMessage($message->id, $message->owner_id, $config->id, $template?->id,
                                $phone, $data, $stagedPath))->onConnection('database')->beforeCommit()
                        );
                    }

                    return $message;
                });
                $stagedPath = null;
            } catch (QueryException $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                $existing = $idempotencyKey
                    ? Message::where('idempotency_key', $idempotencyKey)->first()
                    : null;

                if (! $existing) {
                    throw $e;
                }

                return $this->replay($existing, $conversation, $idempotencyHash);
            }

            $recordStage?->__invoke('persist');
            if ($queued) {
                \App\Support\InboxResponseCache::invalidate((int) $message->owner_id);
                return $message;
            }

            $this->realtime->messageCreated($message, conversation: $conversation);
            $recordStage?->__invoke('broadcast_created');

            return $this->deliver($message, $config, $phone, $data, $file, $template, $headerMedia, $replyTo, $recordStage, $submit);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        } finally {
            if ($stagedPath) {
                Storage::disk('local')->delete($stagedPath);
            }
        }
    }

    public function deliverQueued(Message $message, int $configId, ?int $templateId, string $phone, array $data, ?UploadedFile $file): void
    {
        $config = WhatsappConfig::query()->where('status', 'connected')->find($configId);
        $template = $templateId ? MessageTemplate::query()->find($templateId) : null;
        $conversation = $message->conversation;
        $error = match (true) {
            ! $config || ! $config->access_token || (string) $config->phone_number_id !== ($message->meta['phone_number_id'] ?? '') => 'The WhatsApp connection changed before this message could be sent.',
            $templateId && ! $template?->isApproved() => 'The template is no longer approved.',
            ! $templateId && (! $conversation?->last_inbound_at || $conversation->last_inbound_at->lt(now()->subHours(24))) => 'The 24-hour customer service window has closed. Send an approved template instead.',
            default => null,
        };

        if ($error) {
            $this->finishInterruptedSend($message, 'failed', $error);
            return;
        }

        $this->realtime->messageCreated($message, conversation: $conversation);
        try {
            $headerMedia = $template
                ? (($data['meta']['source'] ?? null) === 'api_enquiry'
                    ? $this->templateMedia->resolveStored($template, $config)
                    : $this->resolveTemplateHeader($template, $config, $file, $data))
                : null;
        } catch (\Throwable $failure) {
            \App\Support\BackendExceptionLog::write($failure, __METHOD__);
            $this->finishInterruptedSend($message, 'failed', $failure instanceof MessagingException
                ? $failure->getMessage() : 'The template attachment could not be prepared.');
            return;
        }

        try {
            $deliver = fn () => $this->deliver($message, $config, $phone, $data, $file, $template, $headerMedia, $message->replyTo,
                submit: ! empty($message->meta['automation_session_id'])
                    ? fn (\Closure $send) => app(\App\Services\Automation\AutomationEngine::class)->submit($message, $send)
                    : null);
            if (! empty($message->meta['automation_session_id'])) {
                DB::transaction(function () use ($message, $deliver): void {
                    Conversation::lockForUpdate()->findOrFail($message->conversation_id);
                    $message->refresh();
                    if ($message->status === 'sending') {
                        try {
                            $deliver();
                        } catch (MessagingException) {
                            // Provider ka failure status transaction ke saath commit hota hai.
                        }
                    }
                });
            } else {
                $deliver();
            }
        } catch (MessagingException) {
            // Delivery has already recorded the failure or the uncertain provider outcome.
        }
    }

    public function finishInterruptedSend(Message $message, string $status, string $detail): void
    {
        $updated = Message::query()->whereKey($message->id)->whereNull('message_id')
            ->whereIn('status', ['sending', 'queued'])->update([
                'status' => $status,
                'error_title' => $status === 'pending' ? 'Delivery unconfirmed' : 'Send failed',
                'error_details' => $detail,
            ]);

        if ($updated) {
            $this->realtime->messageStatusChanged($message->refresh());
        }
    }

    private function deliver(Message $message, WhatsappConfig $config, string $phone, array $data, ?UploadedFile $file,
        ?MessageTemplate $template, ?array $headerMedia, ?Message $replyTo, ?\Closure $recordStage = null, ?\Closure $submit = null): Message
    {
        $type = $message->content_type;
        $enquiry = ($data['meta']['source'] ?? null) === 'api_enquiry';
        $submitted = false;
        try {
            $mediaId = null;
            if ($file instanceof UploadedFile) {
                app(InboundMediaMirror::class)->storeOutgoing($message, $file);
                $mediaId = $this->meta->uploadMessageMedia($config, $file);
                $recordStage?->__invoke('meta_upload');
                $message->update(['media_url' => $mediaId]);
                $this->realtime->messageUpdated($message);
                $recordStage?->__invoke('publish_media');
            }

            if (is_array($data['payload'] ?? null)) {
                $payload = $data['payload'];
            } elseif ($type === 'interactive') {
                $interactive = $data['interactive_payload'];
                $payload = ($interactive['kind'] ?? '') === 'list'
                    ? $this->meta->listPayload(
                        (string) $data['content_text'],
                        (string) ($interactive['button_label'] ?? 'View options'),
                        (array) ($interactive['sections'] ?? []),
                        $interactive['header'] ?? null,
                        $interactive['footer'] ?? null,
                    )
                    : $this->meta->buttonsPayload(
                        (string) $data['content_text'],
                        (array) ($interactive['buttons'] ?? []),
                        $interactive['header'] ?? null,
                        $interactive['footer'] ?? null,
                    );
            } elseif ($type === 'template') {
                $headerMedia = $mediaId ? [
                    'id' => $mediaId,
                    'filename' => $file->getClientOriginalName(),
                ] : $headerMedia;
                $templateParams = [
                    'body' => $data['template_params'] ?? [],
                    'header_text' => $data['header_text'] ?? null,
                    'header_params' => $data['header_params'] ?? null,
                    'button_params' => $data['button_params'] ?? [],
                ];
                $components = $this->templateBuilder->components($template, $templateParams, $headerMedia);
                $payload = $this->meta->templatePayload(
                    $template->name,
                    $data['template_language'] ?? $template->language ?? 'en_US',
                    [],
                    null,
                    $components,
                );
            } elseif ($mediaId) {
                $payload = $this->meta->messageMediaPayload(
                    $type,
                    $mediaId,
                    $data['content_text'] ?? null,
                    $file->getClientOriginalName(),
                    $file->getMimeType(),
                );
            } else {
                $payload = $this->meta->textPayload((string) $data['content_text']);
            }

            if ($replyTo?->message_id) {
                $payload['context'] = ['message_id' => $replyTo->message_id];
            }

            $payload['biz_opaque_callback_data'] = $this->statuses->callbackReference($message);
            $recordStage?->__invoke('build_payload');
            $send = function () use ($config, $phone, &$payload, &$submitted): array {
                $submitted = true;
                return $this->meta->sendMessage($config, $phone, $payload);
            };
            try {
                $result = $submit ? $submit($send) : $send();
            } catch (MetaApiException $rejection) {
                if (! $enquiry || empty($headerMedia['id']) || $rejection->acceptanceUnknown
                    || $rejection->httpStatus < 400 || $rejection->httpStatus >= 500
                    || ! in_array($rejection->providerCode, [131052, 131053], true)) {
                    throw $rejection;
                }

                $submitted = false;
                $headerMedia = $this->templateMedia->refreshStored($template, $config, $headerMedia['id']);
                $payload['template']['components'] = $this->templateBuilder->components($template, $templateParams, $headerMedia);
                $result = $submit ? $submit($send) : $send();
            }
            $recordStage?->__invoke('meta_send');
            $timestamp = $result['timestamp'] ?? null;
            $initialStatus = empty($data['track_api_status']) ? null : data_get($result, 'response.messages.0.message_status');

            $this->updateBeforeReceipt($message, [
                'status' => 'sent',
                'message_id' => $result['wamid'],
                ...match ($initialStatus) {
                    'accepted' => ['meta' => array_merge($message->meta ?? [], ['api_report_initial_status' => 'accepted'])],
                    'held_for_quality_assessment' => ['meta' => array_merge($message->meta ?? [], ['api_report_initial_status' => 'pending'])],
                    default => [],
                },
                'provider_timestamp' => is_numeric($timestamp)
                    ? Carbon::createFromTimestamp((int) $timestamp)
                    : null,
            ]);
            $this->realtime->messageStatusChanged($message);
            $recordStage?->__invoke('publish_status');
        } catch (ConnectionException $caughtException) {
            \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);
            if (! $this->updateBeforeReceipt($message, [
                'status' => $submitted ? 'pending' : 'failed',
                'error_title' => $submitted ? 'Delivery unconfirmed' : 'Upload failed',
                'error_details' => $submitted
                    ? 'The provider response was not received. Check the message status before retrying.'
                    : 'WhatsApp did not confirm the attachment upload. Retry the attachment.',
            ])) {
                return $message;
            }

            $this->realtime->messageStatusChanged($message);

            Log::warning('whatsapp.message.outcome_unknown', [
                'conversation_id' => $message->conversation_id,
                'message_record_id' => $message->id,
            ]);

            throw new MessagingException(
                $message->error_details,
                502,
                $message,
                'temporary_unavailable',
            );
        } catch (MetaApiException $e) {
            \App\Support\BackendExceptionLog::write($e, __METHOD__);
            $status = $submitted && $e->acceptanceUnknown ? 'pending' : 'failed';
            $error = $e->getMessage();
            if ($type === 'template' && $template->mediaHeaderType() && $e->providerCode === 131052) {
                $error = 'WhatsApp could not download the template header media. Check the public URL or replace the saved header media.';
            }
            if ($enquiry) {
                $error = $e->acceptanceUnknown ? 'WhatsApp did not confirm delivery.' : 'WhatsApp rejected the message.';
            }
            if ($e->providerDetails) {
                $error .= ' Details: '.$e->providerDetails;
            }
            $providerCode = $e->providerCode;
            $errorCode = match (true) {
                $providerCode === 190 => 'sender_auth_failed',
                $providerCode === 131049 => 'delivery_restriction',
                $e->acceptanceUnknown || $e->httpStatus >= 500 => 'temporary_unavailable',
                default => 'meta_error',
            };
            if (! $this->updateBeforeReceipt($message, [
                'status' => $status,
                'error_code' => $e->providerCode ?? $e->httpStatus,
                'error_title' => $status === 'pending' ? 'Delivery unconfirmed' : 'Send failed',
                'error_details' => $error,
            ])) {
                return $message;
            }
            $this->realtime->messageStatusChanged($message);

            throw new MessagingException(
                $status === 'pending'
                    ? 'WhatsApp did not confirm whether this message was sent. Check its status before retrying.'
                    : 'WhatsApp could not send the message: '.$error,
                502,
                $message->fresh(),
                $errorCode,
            );
        } catch (MessagingException $e) {
            if (! $this->updateBeforeReceipt($message, [
                'status' => $e->errorCode === 'automation_cancelled' ? 'cancelled' : ($submitted ? 'pending' : 'failed'),
                'error_title' => $submitted ? 'Delivery unconfirmed' : 'Send failed',
                'error_details' => $e->getMessage(),
            ])) {
                return $message;
            }
            $this->realtime->messageStatusChanged($message);

            throw new MessagingException($e->getMessage(), $e->status, $message->fresh(), $e->errorCode);
        } catch (\Throwable $e) {
            \App\Support\BackendExceptionLog::write($e, __METHOD__);
            if ($enquiry && isset($result)) {
                throw $e;
            }
            if (! $this->updateBeforeReceipt($message, [
                'status' => $submitted ? 'pending' : 'failed',
                'error_title' => $submitted ? 'Delivery unconfirmed' : 'Send failed',
                'error_details' => 'An unexpected error occurred while sending.',
            ])) {
                return $message;
            }
            $this->realtime->messageStatusChanged($message);

            throw new MessagingException(
                'WhatsApp could not send the message.',
                502,
                $message->fresh(),
                'template_configuration',
            );
        }

        $this->statuses->flushPending($message);
        $recordStage?->__invoke('reconcile_receipts');

        return $message->refresh();
    }

    private function updateBeforeReceipt(Message $message, array $attributes): bool
    {
        $updated = DB::transaction(function () use ($message, $attributes) {
            $current = Message::query()->lockForUpdate()->findOrFail($message->id);
            if ($current->message_id) {
                return false;
            }

            $current->update($attributes);

            return true;
        });
        $message->refresh();

        return $updated;
    }

    private function resolveTemplateHeader(MessageTemplate $template, WhatsappConfig $config, ?UploadedFile $file, array $data): ?array
    {
        try {
            $url = trim((string) ($data['header_media_url'] ?? ''));
            $type = $template->mediaHeaderType();
            if (! $type) {
                if ($file || $url !== '') {
                    throw new MessagingException('This template does not use a media header.');
                }

                return null;
            }

            if ($file) {
                if ($error = WhatsappMedia::uploadError($file, $type)) {
                    throw new MessagingException($error);
                }

                return null;
            }

            if ($url !== '') {
                $this->templateMedia->validateUrl($url, $type);

                return ['url' => $url, 'filename' => $data['header_filename'] ?? null];
            }

            return $this->templateMedia->resolve($template, $config);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function mediaLabel(string $type): string
    {
        try {
            return match ($type) {
                'image' => 'Photo',
                'video' => 'Video',
                'audio' => 'Audio',
                'document' => 'Document',
                default => 'Message',
            };
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function replay(Message $message, Conversation $conversation, string $requestHash): Message
    {
        try {
            if (
                (int) $message->conversation_id !== (int) $conversation->id
                || ! $message->idempotency_hash
                || ! hash_equals($message->idempotency_hash, $requestHash)
            ) {
                throw new MessagingException('This idempotency key was already used for a different message.', 409);
            }

            if ($message->status === 'failed') {
                throw new MessagingException(
                    $message->error_details ?: 'This message attempt already failed. Submit a new message to retry.',
                    502,
                    $message,
                );
            }

            return $message;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
