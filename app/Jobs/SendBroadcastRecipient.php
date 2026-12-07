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
                if (! $candidate) {
                    return;
                }

                $recipient = $broadcasts->claimRecipient($candidate);
                if (! $recipient) {
                    return;
                }
                $recipient->load(['broadcast.template', 'contact']);
                $broadcast = $recipient->broadcast;
                $template = $broadcast?->template;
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
                    $variables = array_values($recipient->variables ?: []);
                    $personalization = $broadcast->personalization ?: [];

                    $conversation = Conversation::firstOrCreate(
                        ['contact_id' => $contact->id],
                        ['owner_id' => $broadcast->owner_id, 'status' => 'open'],
                    );

                    $idempotencyKey = 'broadcast:'.$broadcast->id.':recipient:'.$recipient->id;
                    if ($recipient->attempt_version) {
                        $idempotencyKey .= ':attempt:'.$recipient->attempt_version;
                    }
                    $message = $messaging->send($conversation, [
                        'track_api_status' => $report !== null,
                        'content_type' => 'template',
                        'template_name' => $template->name,
                        'template_language' => $template->language,
                        'template_params' => $variables,
                        'header_text' => $personalization['header_text'] ?? null,
                        'button_params' => $personalization['button_params'] ?? [],
                        'idempotency_key' => $idempotencyKey,
                    ], $broadcast->user_id, $template, $config);
                } catch (MessagingException $exception) {
                    BackendExceptionLog::write($exception, __METHOD__);
                    $failed = $exception->failedMessage;
                    if ($report) {
                        ApiMessageTracking::finish($report, $failed, $exception->getMessage(), $exception->status >= 500 ? 'meta_error' : 'bad_request');
                    }
                    $unknownOutcome = $failed?->status === 'pending';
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
                    if ($retryable) {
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

                    $error = 'Unexpected error while sending.';
                    if ($report) {
                        ApiMessageTracking::finish($report, null, $error, 'send_failed');
                    }
                    $broadcasts->transitionRecipientStatus($recipient, 'failed', [
                        'error' => $error,
                        'processing_at' => null,
                    ]);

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
}
