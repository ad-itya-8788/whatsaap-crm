<?php

// Ye Meta ke incoming webhooks verify karta hai aur messages, reactions, delivery updates aur template events handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessInboundMessage;
use App\Jobs\SyncTemplateWebhook;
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
    // Meta webhook processing ke dependencies leta hai.
    public function __construct(
        private MessageStatusService $statuses,
        private RealtimeBroadcaster $realtime,
    ) {}

    // Meta ka verification challenge check karta hai.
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

    // Meta IDs se matching WhatsApp config fetch karta hai.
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

    // Webhook signature verify karke Meta events process karta hai.
    public function handle(Request $request): JsonResponse
    {
        $context = ['event_id' => (string) Str::uuid()];
        $receivedAt = microtime(true);
        $appSecret = config('services.whatsapp.app_secret');
        if (! $appSecret) {
            Log::error('whatsapp.webhook.secret_missing', $context);

            return response()->json(['error' => 'Webhook verification is not configured'], 503);
        }

        $rawBody = $request->getContent();
        $signature = $request->header('X-Hub-Signature-256');
        $expected = 'sha256='.hash_hmac('sha256', $rawBody, $appSecret);
        if (! is_string($signature) || ! hash_equals($expected, $signature)) {
            Log::warning('whatsapp.webhook.invalid_signature', $context);

            return response()->json(['error' => 'Invalid webhook signature'], 403);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload['entry'] ?? null)) {
            Log::warning('whatsapp.webhook.invalid_payload', $context);

            return response()->json(['error' => 'Invalid webhook payload'], 400);
        }

        $connections = [];
        $retry = false;
        foreach ($payload['entry'] as $entry) {
            if (! is_array($entry['changes'] ?? null)) {
                Log::warning('whatsapp.webhook.invalid_entry', $context);
                continue;
            }

            foreach ($entry['changes'] as $change) {
                if (! is_array($change)) {
                    Log::warning('whatsapp.webhook.invalid_change', $context);
                    continue;
                }

                try {
                    $accepted = $this->processChange($change, self::metaId($entry['id'] ?? null) ?? '', $request, $connections, $receivedAt, $context);
                    $retry = $retry || ! $accepted;
                } catch (\Throwable $error) {
                    $retry = true;
                    $this->logProcessingFailure($error, $context + [
                        'event_type' => 'change',
                        'phone_number_id' => self::metaId(data_get($change, 'value.metadata.phone_number_id')),
                        'waba_id' => self::metaId($entry['id'] ?? null),
                    ]);
                }
            }
        }

        return $retry
            ? response()->json(['error' => 'Webhook processing incomplete'], 503)
            : response()->json(['ok' => true]);
    }

    // Incoming Meta ID validate karta hai.
    private static function metaId(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[0-9]{1,32}\z/', $value) ? $value : null;
    }

    // Incoming WhatsApp message ID validate karta hai.
    private static function wamid(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\Awamid\.[A-Za-z0-9_+=\/.\-]{1,249}\z/', $value) ? $value : null;
    }

    // Webhook processing failure ka context log karta hai.
    private function logProcessingFailure(\Throwable $error, array $context): void
    {
        Log::error('whatsapp.webhook.processing_failed', $context + [
            'exception_type' => $error::class,
            'sqlstate' => $error instanceof QueryException ? ($error->errorInfo[0] ?? null) : null,
        ]);
    }

    // Meta change ko sahi message ya status handler tak bhejta hai.
    private function processChange(array $change, string $wabaId, Request $request, array &$connections, float $receivedAt, array $context): bool
    {
        $value = $change['value'] ?? null;
        if (! is_array($value)) {
            Log::warning('whatsapp.webhook.invalid_change_value', $context);

            return true;
        }
        $field = $change['field'] ?? '';

        if (in_array($field, TemplateLifecycleService::WEBHOOK_FIELDS, true)) {
            $key = $wabaId.':';
            if (! array_key_exists($key, $connections)) {
                $connections[$key] = $this->resolveConnection($wabaId);
            }
            $config = $connections[$key];

            if ($config) {
                AccountContext::setOwnerId((int) $config->owner_id, $request);
                // Template sync may call the Meta Graph API (slow, can fail); keep it
                // off the webhook hot path so chat messages are never delayed by it.
                SyncTemplateWebhook::dispatch((int) $config->owner_id, (int) $config->id, $field, $value);
            }

            return true;
        }

        $messages = is_array($value['messages'] ?? null) ? $value['messages'] : [];
        $statuses = is_array($value['statuses'] ?? null) ? $value['statuses'] : [];
        $context += [
            'event_type' => $messages !== [] ? 'messages' : ($statuses !== [] ? 'statuses' : 'unsupported'),
            'waba_id' => $wabaId ?: null,
            'phone_number_id' => self::metaId(data_get($value, 'metadata.phone_number_id')),
        ];

        if ($messages === [] && $statuses === []) {
            Log::info('whatsapp.webhook.unsupported_change', $context);

            return true;
        }

        $phoneNumberId = $context['phone_number_id'];
        if ($phoneNumberId === null) {
            foreach ($messages ?: $statuses as $item) {
                Log::warning('whatsapp.webhook.missing_phone_number_id', $context + [
                    'wamid' => self::wamid(data_get($item, 'id')),
                    'mapping' => 'missing_phone_number_id',
                ]);
            }

            return $messages === [];
        }

        $key = $wabaId.':'.$phoneNumberId;
        try {
            if (! array_key_exists($key, $connections)) {
                $connections[$key] = $this->resolveConnection($wabaId, $phoneNumberId);
            }
        } catch (\Throwable $error) {
            foreach ($messages ?: $statuses as $item) {
                $this->logProcessingFailure($error, $context + [
                    'wamid' => self::wamid(data_get($item, 'id')),
                    'mapping' => 'lookup_failed',
                ]);
            }

            return false;
        }
        $config = $connections[$key];

        if (! $config) {
            foreach ($messages ?: $statuses as $item) {
                Log::warning('whatsapp.webhook.connection_unresolved', $context + [
                    'wamid' => self::wamid(data_get($item, 'id')),
                    'mapping' => 'no_unique_active_connection',
                ]);
            }

            return false;
        }

        AccountContext::setOwnerId((int) $config->owner_id, $request);
        $context += ['connection_id' => $config->id, 'owner_id' => $config->owner_id, 'mapping' => 'matched'];

        $resolvedAt = microtime(true);
        $contacts = collect(is_array($value['contacts'] ?? null) ? $value['contacts'] : [])
            ->filter(fn ($contact) => is_array($contact) && is_string($contact['wa_id'] ?? null))
            ->keyBy('wa_id');
        $retry = false;
        foreach ($messages as $messageData) {
            $event = ['event_type' => 'messages', 'wamid' => self::wamid(data_get($messageData, 'id'))] + $context;
            $from = data_get($messageData, 'from');
            if ($event['wamid'] === null || ! is_string($from) || $from === '') {
                Log::warning('whatsapp.webhook.invalid_message', $event);
                continue;
            }

            try {
                $result = $this->ingestInbound($messageData, $contacts->get($from), $config, $receivedAt, $resolvedAt);
                Log::info('whatsapp.webhook.message_processed', $event + ['result' => $result]);
            } catch (\Throwable $error) {
                $retry = true;
                $this->logProcessingFailure($error, $event);
            }
        }

        foreach ($statuses as $statusData) {
            $wamid = self::wamid(data_get($statusData, 'id'));
            if ($wamid === null) {
                Log::warning('whatsapp.webhook.invalid_status', ['event_type' => 'statuses'] + $context);
                continue;
            }

            try {
                $matchingMessage = fn () => Message::query()
                    ->where('owner_id', $config->owner_id)
                    ->where('message_id', $wamid)
                    ->where('sender_type', '!=', 'customer')
                    ->where(fn ($query) => $query->whereNull('meta->phone_number_id')
                        ->orWhere('meta->phone_number_id', $phoneNumberId))
                    ->first();
                $message = $matchingMessage();
                if ($message) {
                    $this->statuses->apply($message, $statusData);
                } elseif (! $this->statuses->applyCorrelated($wamid, $statusData, (int) $config->owner_id, $phoneNumberId)) {
                    $this->statuses->buffer($wamid, $statusData, $phoneNumberId);
                    // The send request may have saved the provider ID while we buffered the event.
                    $message = $matchingMessage();
                    if ($message) {
                        $this->statuses->flushPending($message);
                    }
                }
            } catch (\Throwable $error) {
                $retry = true;
                $this->logProcessingFailure($error, ['event_type' => 'statuses', 'wamid' => $wamid] + $context);
            }
        }

        $observation = [
            'owner_id' => $config->owner_id,
            'connection_id' => $config->id,
            'phone_number_id' => $phoneNumberId,
            'event_type' => $context['event_type'],
            'status' => $retry ? 'failed' : 'processed',
            'message_id' => self::wamid(data_get($messages ?: $statuses, '0.id')),
            'created_at' => \Carbon\CarbonImmutable::createFromTimestamp($receivedAt, config('app.timezone')),
            'processed_at' => $retry ? null : now(),
        ];
        defer(static function () use ($observation): void {
            try {
                DB::table('whatsapp_webhook_events')->insert($observation);
            } catch (\Throwable $error) {
                Log::warning('whatsapp.webhook.monitoring_write_failed', ['exception_type' => $error::class]);
            }
        })->always();

        return ! $retry;
    }

    // Incoming WhatsApp reaction CRM mein sync karta hai.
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
                ->where('owner_id', $contact->owner_id)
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

    // Sender number se existing contact dhoondhta hai.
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

    // Incoming message, contact aur chat ko CRM mein save karta hai.
    private function ingestInbound(array $data, ?array $metaContact, WhatsappConfig $config, float $receivedAt, float $resolvedAt): string
    {
        $wamid = $data['id'];
        if (Message::query()->where('owner_id', $config->owner_id)->where('message_id', $wamid)->exists()) {
            return 'duplicate';
        }

        $from = $data['from'];
        $normalized = Phone::normalize($from);
        $profileName = data_get($metaContact, 'profile.name');
        $name = is_string($profileName) ? $profileName : null;

        if (($data['type'] ?? null) === 'reaction') {
            $this->ingestReaction($data, $from, $normalized, $name);

            return 'reaction_handled';
        }

        [$type, $text, $media] = $this->parseContent($data);
        $replyId = data_get($data, 'interactive.button_reply.id') ?: data_get($data, 'interactive.list_reply.id')
            ?: data_get($data, 'button.payload');
        $replyId = is_string($replyId) && strlen($replyId) <= 255 ? $replyId : null;
        $automationQueued = false;
        $providerAt = ! empty($data['timestamp']) && is_numeric($data['timestamp'])
            ? Carbon::createFromTimestamp((int) $data['timestamp'])
            : null;
        $inboundAt = $providerAt ?? now();

        try {
            $message = DB::transaction(function () use ($wamid, $from, $normalized, $name, $data, $type, $text, $media, $replyId, $config, $inboundAt, &$automationQueued): ?Message {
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

                $automationQueued = \App\Services\Automation\AutomationEngine::receives($conversation->id, $config->id);
                if ($automationQueued) {
                    \App\Services\Automation\AutomationEngine::enqueue(new \App\Jobs\RunAutomation(
                        (int) $config->owner_id, (int) $conversation->id, (int) $config->id,
                        inbound: (int) $message->id, allowAi: (bool) $text,
                    ));
                }

                return $message;
            }, 3);
        } catch (QueryException $e) {
            if (! Message::query()->where('owner_id', $config->owner_id)->where('message_id', $wamid)->exists()) {
                throw $e;
            }

            return 'duplicate';
        }

        DB::afterCommit(function () use ($message, $config, $text, $media, $providerAt, $receivedAt, $resolvedAt, $automationQueued): void {
            $committedAt = microtime(true);
            // Persist first, answer Meta immediately, then broadcast and
            // run follow-up jobs after the response is flushed. This keeps
            // the webhook inside Meta's timeout even when the database or
            // Reverb is momentarily slow.
            defer(fn () => AccountContext::runFor((int) $config->owner_id, function () use ($message, $config, $text, $media, $providerAt, $receivedAt, $resolvedAt, $committedAt, $automationQueued): void {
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

                $autoReply = (bool) $text && ! $automationQueued;
                $mirror = (bool) $media && $config->mirror_inbound_media !== false;
                if (! $autoReply && ! $mirror && $published) {
                    return;
                }

                try {
                    $newJob = fn (bool $autoReply, bool $mirrorMedia, bool $retryRealtime) => new ProcessInboundMessage(
                        (int) $message->id, (int) $config->owner_id, (int) $config->id,
                        (string) $config->phone_number_id, $autoReply, $mirrorMedia, $retryRealtime,
                    );

                    if (config('queue.default') === 'sync') {
                        dispatch_sync($newJob($autoReply, $mirror, ! $published));
                    } else {
                        if ($autoReply || ! $published) {
                            dispatch($newJob($autoReply, false, ! $published)->onQueue(config('queue.inbound_queue')));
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
            }));
        });

        return 'persisted';
    }

    // Meta message se text, type aur media details nikalta hai.
    private function parseContent(array $data): array
    {
        try {
            $type = is_string($data['type'] ?? null) && strlen($data['type']) <= 255 ? $data['type'] : 'unknown';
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
