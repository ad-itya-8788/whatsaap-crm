<?php

// Ye file broadcast message recipient ko bhejna ke liye hai.

namespace App\Jobs;

use App\Exceptions\MessagingException;
use App\Models\BroadcastRecipient;
use App\Models\Conversation;
use App\Models\EnquiryApiLog;
use App\Services\ApiMessageTracking;
use App\Services\BroadcastService;
use App\Services\MessagingService;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendBroadcastRecipient implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120, 300];

    public function __construct(
        public int $recipientId,
        public int $ownerId,
        public ?int $connectionId,
        public ?string $phoneNumberId,
        public ?int $broadcastId = null,
    ) {}

    public function middleware(): array
    {
        try {
            return [(new WithoutOverlapping('broadcast-recipient:'.$this->recipientId))->expireAfter(120)->dontRelease()];
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function handle(MessagingService $messaging, BroadcastService $broadcasts): void
    {
        try {
            $owner = isset($this->ownerId) ? \App\Models\User::find($this->ownerId) : null;
            if (! $owner?->is_active || ! $owner->isOwner()) {
                return;
            }

            AccountContext::runFor($this->ownerId, function () use ($messaging, $broadcasts) {
                $candidate = BroadcastRecipient::query()
                    ->where('owner_id', $this->ownerId)
                    ->with(['broadcast.template', 'contact'])
                    ->find($this->recipientId);
                if (! $candidate || (isset($this->broadcastId) && (int) $candidate->broadcast_id !== $this->broadcastId)) {
                    return;
                }

                if ($candidate->status === 'processing' && $this->attempts() > 1) {
                    $this->recoverInterrupted($candidate, $broadcasts);
                    return;
                }

                $recipient = $broadcasts->claimRecipient($candidate);
                if (! $recipient) {
                    return;
                }
                $recipient->load(['broadcast.template', 'contact']);
                $broadcast = \App\Models\Broadcast::withTrashed()->find($recipient->broadcast_id);
                $recipient->setRelation('broadcast', $broadcast);
                $template = $broadcast?->template;
                if ($broadcast?->trashed() || $broadcast?->status === 'cancelled') {
                    $broadcasts->transitionRecipientStatus($recipient, 'skipped', [
                        'error' => 'Cancelled before processing.', 'processing_at' => null,
                    ]);
                    return;
                }
                $contact = $recipient->contact;
                $config = \App\Models\WhatsappConfig::query()
                    ->whereKey($this->connectionId)
                    ->where('phone_number_id', $this->phoneNumberId)
                    ->where('status', 'connected')->first();
                $report = EnquiryApiLog::where('broadcast_recipient_id', $recipient->id)->first();

                if (! $broadcast || ! $template || ! $contact || ! $config) {
                    $error = 'Broadcast, template, contact, or WhatsApp connection is no longer available.';
                    if ($report) {
                        ApiMessageTracking::finish($report, null, $error, 'recipient_unavailable');
                    }
                    $broadcasts->transitionRecipientStatus($recipient, 'failed', [
                        'error' => $error,
                        'processing_at' => null,
                    ]);

                    return;
                }

                try {
                    if (! $broadcasts->recipientStillEligible($broadcast, $contact->id)) {
                        $error = 'Contact no longer matches the broadcast audience.';
                        if ($report) {
                            ApiMessageTracking::finish($report, null, $error, 'recipient_ineligible');
                        }
                        $broadcasts->transitionRecipientStatus($recipient, 'skipped', [
                            'error' => $error, 'processing_at' => null,
                        ]);

                        return;
                    }

                    $variables = $recipient->variables ?: [];
                    $personalization = $broadcast->personalization ?: [];

                    $conversation = Conversation::firstOrCreate(
                        ['contact_id' => $contact->id],
                        ['owner_id' => $broadcast->owner_id, 'status' => 'open'],
                    );

                    $idempotencyKey = $this->messageKey($recipient);
                    $message = $messaging->send($conversation, [
                        'track_api_status' => $report !== null,
                        'content_type' => 'template',
                        'template_name' => $template->name,
                        'template_language' => $template->language,
                        'template_params' => $variables,
                        'header_text' => $personalization['header_text'] ?? null,
                        'button_params' => $personalization['button_params'] ?? [],
                        'idempotency_key' => $idempotencyKey,
                        'meta' => ['source' => 'broadcast', 'broadcast_id' => $broadcast->id],
                    ], $broadcast->user_id, $template, $config, submit: function (\Closure $send) use ($recipient, $broadcast) {
                        return DB::transaction(function () use ($send, $recipient, $broadcast) {
                            $current = \App\Models\Broadcast::withTrashed()->lockForUpdate()->find($broadcast->id);
                            if (! $current || $current->trashed() || $current->status === 'cancelled'
                                || ! $current->recipients()->whereKey($recipient->id)->where('status', 'processing')
                                    ->where('attempt_count', $recipient->attempt_count)->exists()) {
                                throw new MessagingException('Cancelled before processing.', 409, errorCode: 'broadcast_cancelled');
                            }

                            if (! in_array($current->status, ['queued', 'sending'], true)) {
                                throw new MessagingException('The broadcast is paused or stalled.', 409, errorCode: 'broadcast_inactive');
                            }

                            return $send();
                        });
                    });
                } catch (MessagingException $exception) {
                    BackendExceptionLog::write($exception, __METHOD__);
                    if ($exception->errorCode === 'broadcast_cancelled') {
                        $broadcasts->transitionRecipientStatus($recipient, 'skipped', [
                            'error' => 'Cancelled before processing.', 'processing_at' => null,
                        ]);
                        return;
                    }
                    if ($exception->errorCode === 'broadcast_inactive') {
                        $broadcasts->transitionRecipientStatus($recipient, 'queued', [
                            'processing_at' => null, 'attempt_version' => $recipient->attempt_version + 1,
                        ]);
                        $current = \App\Models\Broadcast::query()->find($recipient->broadcast_id);
                        if ($current && in_array($current->status, ['queued', 'sending'], true)) {
                            throw $exception;
                        }
                        return;
                    }
                    $failed = $exception->failedMessage ?? \App\Models\Message::where('idempotency_key', $this->messageKey($recipient))->first();
                    if ($report) {
                        ApiMessageTracking::finish($report, $failed, $exception->getMessage(), $exception->status >= 500 ? 'meta_error' : 'bad_request');
                    }
                    $unknownOutcome = $failed && ($failed->message_id || in_array($failed->status, ['sending', 'pending'], true));
                    $retryable = ! $unknownOutcome
                        && ($exception->status === 408 || $exception->status === 429 || $exception->status >= 500)
                        && $this->attempts() < $this->tries;
                    $broadcasts->transitionRecipientStatus($recipient, $retryable ? 'queued' : 'failed', [
                        'message_id' => $failed?->id,
                        'error' => $exception->getMessage(),
                        'provider_error' => $failed ? [
                            'code' => $failed->error_code,
                            'title' => $failed->error_title,
                            'details' => $failed->error_details,
                        ] : null,
                        'processing_at' => null,
                        'attempt_version' => $retryable ? $recipient->attempt_version + 1 : $recipient->attempt_version,
                    ]);
                    if ($retryable && $recipient->fresh()?->status === 'queued') {
                        throw $exception;
                    }

                    return;
                } catch (Throwable $exception) {
                    BackendExceptionLog::write($exception, __METHOD__);
                    Log::error('broadcast.recipient.failed', [
                        'broadcast_id' => $broadcast->id,
                        'recipient_id' => $recipient->id,
                        'exception_type' => $exception::class,
                    ]);

                    $this->recoverInterrupted($recipient, $broadcasts);

                    return;
                }

                $message = $message->fresh() ?: $message;
                if ($report) {
                    ApiMessageTracking::finish($report, $message);
                }
                $accepted = in_array($message->status, ['sent', 'delivered', 'read'], true);
                $broadcasts->transitionRecipientStatus(
                    $recipient,
                    $accepted ? $message->status : 'failed',
                    [
                        'message_id' => $message->id,
                        'sent_at' => $message->message_id ? now() : null,
                        'error' => $accepted
                            ? null
                            : ($message->error_details ?: 'WhatsApp has not confirmed acceptance; this recipient was not retried automatically.'),
                        'provider_error' => $accepted ? null : [
                            'code' => $message->error_code,
                            'title' => $message->error_title,
                            'details' => $message->error_details,
                        ],
                        'processing_at' => null,
                    ],
                );
            });
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function failed(\Throwable $error): void
    {
        if (! isset($this->ownerId)) {
            return;
        }
        AccountContext::runFor($this->ownerId, function (): void {
            $recipient = BroadcastRecipient::query()->find($this->recipientId);
            if ($recipient?->status === 'processing') {
                $this->recoverInterrupted($recipient, app(BroadcastService::class));
            }
        });
    }

    private function recoverInterrupted(BroadcastRecipient $recipient, BroadcastService $broadcasts): void
    {
        $message = \App\Models\Message::query()->where('idempotency_key', $this->messageKey($recipient))->first();
        if ($message?->status === 'sending') {
            app(MessagingService::class)->finishInterruptedSend($message, 'pending', 'The worker stopped before WhatsApp confirmed submission.');
            $message->refresh();
        }
        $accepted = in_array($message?->status, ['sent', 'delivered', 'read'], true);
        $broadcast = \App\Models\Broadcast::withTrashed()->find($recipient->broadcast_id);
        $status = $accepted ? $message->status : ($message === null && ($broadcast?->trashed() || $broadcast?->status === 'cancelled') ? 'skipped' : 'failed');
        $error = $accepted ? null : match ($status) {
            'skipped' => 'Cancelled before processing.',
            default => $message?->error_details ?? 'The worker stopped before completing the send.',
        };
        $broadcasts->transitionRecipientStatus($recipient, $status, [
            'message_id' => $message?->id, 'processing_at' => null,
            'sent_at' => $message?->message_id ? ($message->provider_timestamp ?? now()) : null,
            'error' => $error,
        ]);
        $report = EnquiryApiLog::where('broadcast_recipient_id', $recipient->id)->first();
        if ($report && $status !== 'skipped') {
            ApiMessageTracking::finish($report, $message, $error);
        }
    }

    private function messageKey(BroadcastRecipient $recipient): string
    {
        $key = 'broadcast:'.$recipient->broadcast_id.':recipient:'.$recipient->id;

        return $recipient->attempt_version ? $key.':attempt:'.$recipient->attempt_version : $key;
    }
}
