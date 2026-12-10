<?php

// Ye file authorized users ko live chat aur notification events bhejna ke liye hai.

namespace App\Services;

use App\Events\ConversationActivity;
use App\Events\ConversationDeleted;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Events\MessageDeleted;
use App\Events\MessageStatusChanged;
use App\Events\MessageUpdated;
use App\Events\NotificationCreated;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\User;
use App\Support\BackendExceptionLog;
use App\Support\InboxResponseCache;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\Log;
use Throwable;

class RealtimeBroadcaster
{
    public function __construct(private RealtimePayload $payload) {}

    public function messageCreated(Message $message, ?float $webhookReceivedAt = null, ?Conversation $conversation = null): bool
    {
        try {
            if ($this->pollingOnly((int) $message->owner_id)) {
                return true;
            }
            // The message-created observer may have loaded the conversation before the inbox update.
            $conversation = $conversation?->refresh() ?? $message->conversation()->firstOrFail();
            return $this->dispatch(new MessageCreated(
                (int) $conversation->owner_id,
                (int) $message->conversation_id,
                $this->payload->message($message),
                $this->payload->conversation($conversation),
                $this->recipients($conversation),
                $webhookReceivedAt,
            ));
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            return false;
        }
    }

    public function messageUpdated(Message $message): void
    {
        try {
            if ($this->pollingOnly((int) $message->owner_id)) {
                return;
            }
            $fresh = $message->fresh() ?: $message;
            $conversation = $this->conversationFor($fresh);
            $this->dispatch(new MessageUpdated(
                (int) $conversation->owner_id,
                (int) $fresh->conversation_id,
                $this->payload->message($fresh),
                $this->recipients($conversation),
            ));
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
        }
    }

    public function messageStatusChanged(Message $message): void
    {
        if ($message->queue_connection_id !== null || ($message->meta['queue_managed'] ?? false)) {
            MessageQueueJobs::changed((int) $message->owner_id, 'message', (int) $message->id, $message->status);
        }
        try {
            if ($this->pollingOnly((int) $message->owner_id)) {
                return;
            }
            $fresh = $message->fresh() ?: $message;
            $conversation = $this->conversationFor($fresh);
            $this->dispatch(new MessageStatusChanged(
                (int) $conversation->owner_id,
                (int) $fresh->conversation_id,
                $this->payload->message($fresh),
                $this->recipients($conversation),
            ));
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
        }
    }

    public function messageDeleted(Message $message, Conversation $conversation): void
    {
        try {
            if ($this->pollingOnly((int) $conversation->owner_id)) {
                return;
            }
            $this->dispatch(new MessageDeleted(
                (int) $conversation->owner_id,
                (int) $message->conversation_id,
                (int) $message->id,
                $this->payload->conversation($conversation),
                $this->recipients($conversation),
            ));
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function conversationUpdated(Conversation $conversation, array $extraRecipients = []): void
    {
        try {
            if ($this->pollingOnly((int) $conversation->owner_id)) {
                return;
            }
            $recipients = $this->recipients($conversation);
            if ($conversation->isTemplateOnly()) {
                $extraRecipients = [];
            }

            $this->dispatch(new ConversationUpdated(
                (int) $conversation->owner_id,
                $this->payload->conversation($conversation),
                $recipients,
            ));
            $removed = User::query()->where('is_active', true)->inWorkspace($conversation->owner_id)
                ->whereIn('id', array_diff(array_filter($extraRecipients), $recipients))->pluck('id')->all();
            if ($removed) {
                $this->dispatch(new ConversationDeleted((int) $conversation->owner_id, $conversation->id, $removed));
            }
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function conversationDeleted(int $conversationId, array $recipients = []): void
    {
        try {
            $this->dispatch(new ConversationDeleted(\App\Support\AccountContext::currentOwnerId(), $conversationId, $recipients));
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function notificationCreated(Notification $notification): void
    {
        try {
            if (! User::query()->inWorkspace($notification->owner_id)
                ->where('is_active', true)->whereKey($notification->user_id)->exists()) {
                return;
            }

            $this->dispatch(new NotificationCreated((int) $notification->owner_id, (int) $notification->user_id, [
                'id' => (int) $notification->id,
                'type' => $notification->type,
                'title' => $notification->title,
                'body' => $notification->body,
                'data' => $notification->data,
                'created_at' => $notification->created_at?->toISOString(),
            ]));
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function conversationActivity(Conversation $conversation, string $kind, string $key, bool $active, ?User $actor = null): void
    {
        try {
            if (config('broadcasting.default') === 'null') {
                return;
            }

            try {
                $recipients = array_values(array_filter(
                    $this->recipients($conversation),
                    fn ($id) => (int) $id !== (int) $actor?->id,
                ));

                if ($recipients) {
                    $this->dispatch(new ConversationActivity((int) $conversation->owner_id, $recipients, [
                        'conversation_id' => $conversation->id,
                        'kind' => $kind,
                        'key' => $key,
                        'active' => $active,
                        'name' => $actor?->name,
                    ]));
                }
            } catch (Throwable $error) {
                BackendExceptionLog::write($error, __METHOD__);
                Log::warning('realtime.activity_failed', ['error_type' => $error::class]);
            }
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function recipients(Conversation $conversation): array
    {
        try {
            if ($conversation->isTemplateOnly()) {
                $owner = User::find($conversation->owner_id);
                return $owner?->is_active && $owner->isOwner() && ! $owner->requiresSignupVerification() && $owner->hasModuleAccess('inbox')
                    ? [$owner->id] : [];
            }
            $members = User::query()->where('is_active', true)->inWorkspace($conversation->owner_id)
                ->with('assignedRole')->get();
            $owner = $members->find($conversation->owner_id);
            if (! $owner?->isOwner() || $owner->requiresSignupVerification()) {
                return [];
            }

            $roles = $members->reject(fn (User $user) => $user->isOwner())
                ->pluck('assignedRole')->filter()->unique('id');
            $actions = $roles->isEmpty() ? [] : PermissionCatalog::actionsForRoles($roles,
                Organization::query()->where('owner_user_id', $owner->id)->value('id'));

            return $members->filter(function (User $user) use ($conversation, $actions) {
                if ($user->isOwner()) {
                    return $user->hasModuleAccess('inbox');
                }
                $inbox = $actions[$user->role_id]['inbox'] ?? [];

                return $inbox === ['view'] || ((int) $conversation->assigned_agent_id === $user->id && in_array('view', $inbox, true));
            })->pluck('id')->values()->all();
        } catch (Throwable $error) {
            BackendExceptionLog::write($error, __METHOD__);
            Log::warning('realtime.recipients_failed', ['error_type' => $error::class]);

            return [];
        }
    }

    private function conversationFor(Message $message): Conversation
    {
        try {
            return $message->conversation()->firstOrFail();
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    /**
     * Invalidate the short-lived inbox response cache for this workspace.
     *
     * Every realtime event is a durable signal that the inbox changed, so a
     * per-workspace version segment is enough to invalidate list and thread
     * caches without tracking every filter combination.
     */
    private function bumpInboxCacheVersion(ShouldBroadcastNow $event): void
    {
        try {
            // Typing/presence and notification events do not change persisted
            // inbox data, so they must not evict list/thread response caches.
            if ($event instanceof ConversationActivity || $event instanceof NotificationCreated) {
                return;
            }

            $ownerId = property_exists($event, 'ownerId') ? (int) $event->ownerId : 0;
            if ($ownerId <= 0 || app()->runningUnitTests()) {
                return;
            }

            InboxResponseCache::invalidate($ownerId);
        } catch (Throwable $error) {
            BackendExceptionLog::write($error, __METHOD__);
        }
    }

    private function dispatch(ShouldBroadcastNow $event): bool
    {
        try {
            $this->bumpInboxCacheVersion($event);
            event($event);

            return true;
        } catch (Throwable $error) {
            BackendExceptionLog::write($error, __METHOD__);
            Log::warning('realtime.broadcast_failed', [
                'event' => $event::class,
                'exception_type' => $error::class,
            ]);

            return false;
        }
    }

    private function pollingOnly(int $ownerId): bool
    {
        if (! in_array(config('broadcasting.default'), [null, 'null'], true)) {
            return false;
        }

        if ($ownerId > 0 && ! app()->runningUnitTests()) {
            InboxResponseCache::invalidate($ownerId);
        }

        return true;
    }
}
