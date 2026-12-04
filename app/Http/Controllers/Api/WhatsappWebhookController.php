<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessInboundMessage;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\WhatsappConfig;
use App\Models\User;
use App\Services\MessageStatusService;
use App\Services\RealtimeBroadcaster;
use App\Services\TemplateLifecycleService;
use App\Support\AccountContext;
use App\Support\Phone;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

class WhatsappWebhookController extends Controller
{
    public function __construct(
        private MessageStatusService $statuses,
        private TemplateLifecycleService $templates,
        private RealtimeBroadcaster $realtime,
    ) {}

    public function verify(Request $request): JsonResponse|Response
    {
        try {
            $mode = $request->query('hub_mode') ?? $request->query('hub.mode');
            $token = $request->query('hub_verify_token') ?? $request->query('hub.verify_token');
            $challenge = $request->query('hub_challenge') ?? $request->query('hub.challenge');
            $expected = (string) config('services.whatsapp.verify_token');

            if ($mode === 'subscribe' && $expected !== '' && hash_equals($expected, (string) $token)) {
                return response($challenge, 200)->header('Content-Type', 'text/plain');
            }

            if ($mode === 'subscribe' && $token) {
                $configs = WhatsappConfig::query()->withoutGlobalScope('account')->get(['verify_token']);
                foreach ($configs as $config) {
                    try {
                        if ($config->verify_token && hash_equals((string) $config->verify_token, (string) $token)) {
                            return response($challenge, 200)->header('Content-Type', 'text/plain');
                        }
                    } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                        continue;
                    }
                }
            }

            return response()->json(['error' => 'Verification failed'], 403);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function resolveConnection(string $wabaId, ?string $phoneNumberId = null): ?WhatsappConfig
    {
        if ($wabaId === '') {
            return null;
        }

        $matches = WhatsappConfig::withoutGlobalScope('account')
            ->where('waba_id', $wabaId)
            ->where('status', 'connected')
            ->when($phoneNumberId !== null, fn ($query) => $query->where('phone_number_id', $phoneNumberId))
            ->limit(2)->get();

        if ($matches->count() !== 1) {
            return null;
        }

        $config = $matches->first();
        $owner = User::find($config->owner_id);

        return $owner?->is_active && $owner->isOwner() ? $config : null;
    }

    public function handle(Request $request): JsonResponse
    {
        try {
            $receivedAt = microtime(true);
            $appSecret = config('services.whatsapp.app_secret');
            if (! $appSecret) {
                return response()->json(['error' => 'Webhook verification is not configured'], 503);
            }

            $signature = $request->header('X-Hub-Signature-256');
            $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $appSecret);
            if (! $signature || ! hash_equals($expected, $signature)) {
                return response()->json(['error' => 'Invalid webhook signature'], 403);
            }

            try {
                $connections = [];
                foreach (($request->input('entry') ?? []) as $entry) {
                    foreach (($entry['changes'] ?? []) as $change) {
                        $value = $change['value'] ?? [];
                        $field = $change['field'] ?? '';
                        $wabaId = (string) ($entry['id'] ?? '');

                        if (in_array($field, TemplateLifecycleService::WEBHOOK_FIELDS, true)) {
                            $key = $wabaId.':';
                            if (! array_key_exists($key, $connections)) {
                                $connections[$key] = $this->resolveConnection($wabaId);
                            }
                            $config = $connections[$key];

                            if ($config) {
                                AccountContext::setOwnerId((int) $config->owner_id, $request);
                                $this->templates->syncFromWebhook($config, $field, $value);
                            }

                            continue;
                        }

                        $phoneNumberId = (string) data_get($value, 'metadata.phone_number_id', '');
                        if ($phoneNumberId === '') {
                            continue;
                        }

                        $key = $wabaId.':'.$phoneNumberId;
                        if (! array_key_exists($key, $connections)) {
                            $connections[$key] = $this->resolveConnection($wabaId, $phoneNumberId);
                        }
                        $config = $connections[$key];

                        if (! $config) {
                            continue;
                        }

                        AccountContext::setOwnerId((int) $config->owner_id, $request);

                        $resolvedAt = microtime(true);
                        $contacts = collect($value['contacts'] ?? [])->keyBy('wa_id');
                        foreach (($value['messages'] ?? []) as $messageData) {
                            $this->ingestInbound(
                                $messageData,
                                $contacts->get($messageData['from'] ?? ''),
                                $config,
                                $receivedAt,
                                $resolvedAt,
                            );
                        }

                        foreach (($value['statuses'] ?? []) as $statusData) {
                            $wamid = $statusData['id'] ?? null;
                            if (! $wamid) {
                                continue;
                            }
                            $matchingMessage = fn () => Message::where('message_id', $wamid)
                                ->where('sender_type', '!=', 'customer')
                                ->where(fn ($query) => $query->whereNull('meta->phone_number_id')
                                    ->orWhere('meta->phone_number_id', $phoneNumberId))
                                ->first();
                            $message = $matchingMessage();
                            if ($message) {
                                $this->statuses->apply($message, $statusData);
                            } else {
                                $this->statuses->buffer($wamid, $statusData, $phoneNumberId);

                                // The send request may have saved the provider ID while we buffered the event.
                                $message = $matchingMessage();
                                if ($message) {
                                    $this->statuses->flushPending($message);
                                }
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                Log::error('whatsapp.webhook.error', ['exception_type' => $e::class]);

                return response()->json(['error' => 'Webhook processing failed'], 500);
            }

            return response()->json(['ok' => true]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function ingestReaction(array $data, string $from, ?string $normalized, ?string $name): void
    {
        try {
            $targetId = data_get($data, 'reaction.message_id');
            $emoji = trim((string) (data_get($data, 'reaction.emoji') ?? ''));

            $contact = $this->findInboundContact($from, $normalized);
            $contact?->fillMissingName($name);
            if (! $contact || ! $targetId) {
                return;
            }

            $message = Message::query()
                ->where('message_id', $targetId)
                ->whereHas('conversation', fn ($query) => $query->where('contact_id', $contact->id))
                ->first();
            if (! $message) {
                return;
            }

            $query = MessageReaction::query()
                ->where('message_id', $message->id)
                ->where('actor_type', 'customer')
                ->where('actor_id', $contact->id);

            if ($emoji === '') {
                $query->delete();
                $this->realtime->messageUpdated($message->fresh());

                return;
            }

            MessageReaction::query()->updateOrCreate(
                [
                    'message_id' => $message->id,
                    'actor_type' => 'customer',
                    'actor_id' => $contact->id,
                ],
                [
                    'emoji' => $emoji,
                ],
            );
            $this->realtime->messageUpdated($message->fresh());
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function findInboundContact(string $from, ?string $normalized, bool $lock = false): ?Contact
    {
        try {
            $contacts = Contact::query();
            if ($lock) {
                $contacts->lockForUpdate();
            }

            return ($normalized ? (clone $contacts)->where('phone_normalized', $normalized)->first() : null)
                ?? $contacts->where('wa_user_id', $from)->first();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function ingestInbound(array $data, ?array $metaContact, WhatsappConfig $config, float $receivedAt, float $resolvedAt): void
    {
        try {
            $wamid = $data['id'] ?? null;
            if (! is_string($wamid) || $wamid === '' || Message::where('message_id', $wamid)->exists()) {
                return;
            }

            $from = $data['from'] ?? null;
            if (! is_string($from) || $from === '') {
                return;
            }

            $normalized = Phone::normalize($from);
            $profileName = data_get($metaContact, 'profile.name');
            $name = is_string($profileName) ? $profileName : null;

            if (($data['type'] ?? null) === 'reaction') {
                $this->ingestReaction($data, $from, $normalized, $name);

                return;
            }

            [$type, $text, $media] = $this->parseContent($data);
            $replyId = data_get($data, 'interactive.button_reply.id') ?: data_get($data, 'interactive.list_reply.id');
            $providerAt = ! empty($data['timestamp']) && is_numeric($data['timestamp'])
                ? Carbon::createFromTimestamp((int) $data['timestamp'])
                : null;
            $inboundAt = $providerAt ?? now();

            try {
                $message = DB::transaction(function () use ($wamid, $from, $normalized, $name, $data, $type, $text, $media, $replyId, $config, $inboundAt): ?Message {
                    $contact = $this->findInboundContact($from, $normalized, lock: true)
                        ?? Contact::query()->lockForUpdate()->createOrFirst(
                            $normalized ? ['owner_id' => $config->owner_id, 'phone_normalized' => $normalized] : ['owner_id' => $config->owner_id, 'wa_user_id' => $from],
                            [
                                'owner_id' => $config->owner_id,
                                'phone' => $from,
                                'name' => Contact::providedName($name, $from),
                                'wa_user_id' => $from,
                            ],
                        );

                    if (! $contact->wasRecentlyCreated) {
                        $contact->fillMissingName($name);
                    }

                    $conversation = Conversation::firstOrCreate(
                        ['owner_id' => $config->owner_id, 'contact_id' => $contact->id],
                        ['owner_id' => $config->owner_id, 'status' => 'open'],
                    );
                    $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);

                    $message = new Message([
                        'owner_id' => $config->owner_id,
                        'conversation_id' => $conversation->id,
                        'sender_type' => 'customer',
                        'content_type' => $type,
                        'content_text' => $text,
                        'media_url' => $media,
                        'media_type' => $data[$type]['mime_type'] ?? null,
                        'filename' => $data[$type]['filename'] ?? null,
                        'message_id' => $wamid,
                        'status' => 'received',
                        'provider_timestamp' => $inboundAt,
                        'interactive_reply_id' => $replyId,
                        'interactive_payload' => $data['interactive'] ?? null,
                        'meta' => array_merge($data, ['phone_number_id' => $config->phone_number_id]),
                    ]);

                    $message->setRelation('conversation', $conversation);
                    $message->save();
                    $updates = ['status' => 'open', 'unread_count' => (int) $conversation->unread_count + 1];

                    if (! $conversation->last_message_at || $inboundAt->gte($conversation->last_message_at)) {
                        $updates['last_message_text'] = $text ? Str::limit($text, 500, '') : $type;
                        $updates['last_message_at'] = $inboundAt;
                    }

                    if (! $conversation->last_inbound_at || $inboundAt->gt($conversation->last_inbound_at)) {
                        $updates['last_inbound_at'] = $inboundAt;
                    }

                    if (! $conversation->first_inbound_at || $inboundAt->lt($conversation->first_inbound_at)) {
                        $updates['first_inbound_at'] = $inboundAt;
                    }

                    $conversation->update($updates);

                    return $message;
                }, 3);
            } catch (QueryException $e) {
                \App\Support\BackendExceptionLog::write($e, __METHOD__);
                if (! $wamid || ! Message::where('message_id', $wamid)->exists()) {
                    throw $e;
                }

                return;
            }

            DB::afterCommit(function () use ($message, $config, $text, $media, $providerAt, $receivedAt, $resolvedAt): void {
                $committedAt = microtime(true);
                try {
                    $published = $this->realtime->messageCreated($message, $receivedAt, $message->getRelation('conversation'));
                } catch (\Throwable $error) {
                    Log::warning('whatsapp.inbound.publish_failed', [
                        'message_id' => $message->id, 'owner_id' => $config->owner_id, 'exception_type' => $error::class,
                    ]);
                    $published = false;
                }
                Log::info('whatsapp.inbound.timeline', [
                    'message_id' => $message->id,
                    'owner_id' => $config->owner_id,
                    'connection_id' => $config->id,
                    'provider_at' => $providerAt?->toISOString(),
                    'received_at' => $receivedAt,
                    'provider_to_receipt_ms' => $providerAt ? (int) round(($receivedAt - $providerAt->getTimestamp()) * 1000) : null,
                    'connection_resolved_at' => $resolvedAt,
                    'committed_at' => $committedAt,
                    'publish_finished_at' => microtime(true),
                    'publish_succeeded' => $published,
                ]);

                $mirror = (bool) $media && $config->mirror_inbound_media !== false;
                if (! $text && ! $mirror && $published) {
                    return;
                }

                try {
                    $newJob = fn (bool $autoReply, bool $mirrorMedia, bool $retryRealtime) => new ProcessInboundMessage(
                        (int) $message->id, (int) $config->owner_id, (int) $config->id,
                        (string) $config->phone_number_id, $autoReply, $mirrorMedia, $retryRealtime,
                    );

                    if (config('queue.default') === 'sync') {
                        $job = $newJob((bool) $text, $mirror, ! $published);
                        defer(fn () => dispatch_sync($job));
                    } else {
                        if ($text || ! $published) {
                            dispatch($newJob((bool) $text, false, ! $published)->onQueue(config('queue.inbound_queue')));
                        }
                        if ($mirror) {
                            dispatch($newJob(false, true, false));
                        }
                    }
                } catch (\Throwable $error) {
                    Log::warning('whatsapp.inbound.enqueue_failed', [
                        'message_id' => $message->id, 'owner_id' => $config->owner_id, 'exception_type' => $error::class,
                    ]);
                }
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function parseContent(array $data): array
    {
        try {
            $type = $data['type'] ?? 'text';
            $text = null;
            $media = null;

            if ($type === 'text') {
                $text = data_get($data, 'text.body');
            } elseif (in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
                $text = data_get($data, "{$type}.caption");
                $media = data_get($data, "{$type}.id");
            } elseif ($type === 'interactive') {
                $text = data_get($data, 'interactive.button_reply.title') ?? data_get($data, 'interactive.list_reply.title');
            } elseif ($type === 'button') {
                $text = data_get($data, 'button.text');
            } elseif ($type === 'reaction') {
                $text = data_get($data, 'reaction.emoji');
            } elseif ($type === 'location') {
                $text = trim((data_get($data, 'location.name') ?? '').' '.(data_get($data, 'location.address') ?? ''));
            }

            return [$type, $text, $media];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
