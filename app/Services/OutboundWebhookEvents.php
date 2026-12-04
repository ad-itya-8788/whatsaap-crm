<?php

// Ye file CRM changes se outbound webhook deliveries taiyar karna ke liye hai.

namespace App\Services;

use App\Jobs\DeliverOutboundWebhook;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class OutboundWebhookEvents
{
    public function conversationCreated(Conversation $conversation): void
    {
        try {
            $this->emit('conversation.created', [
                'conversation_id' => $conversation->id,
                'contact_id' => $conversation->contact_id,
            ], (int) $conversation->owner_id);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function messageCreated(Message $message): void
    {
        try {
            if ($message->sender_type === 'customer' && $message->message_id) {
                $this->emit('message.received', [
                    'conversation_id' => $message->conversation_id,
                    'contact_id' => $message->conversation?->contact_id,
                    'whatsapp_message_id' => $message->message_id,
                    'content_type' => $message->content_type,
                    'text' => $message->content_text,
                ], (int) $message->owner_id);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function messageUpdated(Message $message): void
    {
        try {
            if ($message->wasChanged('status') && $message->sender_type !== 'customer' && $message->message_id) {
                $this->emit('message.status_updated', [
                    'whatsapp_message_id' => $message->message_id,
                    'conversation_id' => $message->conversation_id,
                    'status' => $message->status,
                ], (int) $message->owner_id);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function emit(string $event, array $data, int $ownerId): void
    {
        try {
            DB::afterCommit(function () use ($event, $data, $ownerId) {
                try {
                    WebhookEndpoint::query()->where('owner_id', $ownerId)->where('is_active', true)->whereJsonContains('events', $event)
                        ->eachById(function (WebhookEndpoint $endpoint) use ($event, $data, $ownerId) {
                            try {
                                DeliverOutboundWebhook::dispatch($endpoint->id, [
                                    'id' => (string) Str::uuid(),
                                    'event' => $event,
                                    'occurred_at' => now()->toISOString(),
                                    'account_id' => (string) $ownerId,
                                    'data' => $data,
                                ]);
                            } catch (\Throwable $unexpectedError) {
                                \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                                throw $unexpectedError;
                            }
                        });
                } catch (Throwable $caughtException) {
                    \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);
                    Log::warning('Could not enqueue CRM webhook delivery.', ['event' => $event]);
                }
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
