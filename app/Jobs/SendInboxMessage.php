<?php

namespace App\Jobs;

use App\Models\Message;
use App\Models\User;
use App\Services\MessagingService;
use App\Support\AccountContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class SendInboxMessage implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(
        public int $messageId,
        public int $ownerId,
        public int $connectionId,
        public ?int $templateId,
        public string $phone,
        public array $data,
        public ?string $filePath,
    ) {}

    public function handle(MessagingService $messaging): void
    {
        AccountContext::runFor($this->ownerId, function () use ($messaging) {
            $message = Message::find($this->messageId);
            if ($message?->status === 'sending') {
                if ($this->attempts() > 1) {
                    $this->failed();
                }
                return;
            }

            if (! $message || $message->status !== 'queued') {
                $this->removeUpload();
                return;
            }

            if (! Message::whereKey($message->id)->where('status', 'queued')->update([
                'status' => 'sending',
                'queue_connection_id' => $this->connectionId,
                'queue_attempts' => \Illuminate\Support\Facades\DB::raw('queue_attempts + 1'),
            ])) {
                return;
            }

            $this->syncReport($message->refresh());
            \App\Services\MessageQueueJobs::changed($this->ownerId, 'message', $this->messageId, 'sending');
            $owner = User::find($this->ownerId);
            if (! $owner?->is_active || ! $owner->isOwner()) {
                $messaging->finishInterruptedSend($message, 'failed', 'The workspace is no longer active.');
                $this->syncReport($message->refresh());
                $this->removeUpload();
                return;
            }

            $file = null;
            if ($this->filePath) {
                $path = Storage::disk('local')->path($this->filePath);
                if (! is_file($path) || ! is_readable($path)) {
                    $messaging->finishInterruptedSend($message, 'failed', 'The queued attachment is unavailable. Attach it again to retry.');
                    $this->syncReport($message->refresh());
                    $this->removeUpload();
                    return;
                }
                $file = new UploadedFile($path, $message->filename ?: 'attachment', $message->media_type, null, true);
            }

            try {
                $messaging->deliverQueued($message->refresh(), $this->connectionId, $this->templateId, $this->phone, $this->data, $file);
            } finally {
                $this->syncReport($message->refresh());
                $this->removeUpload();
            }
        });
    }

    public function failed(): void
    {
        AccountContext::runFor($this->ownerId, function () {
            if ($message = Message::find($this->messageId)) {
                $started = $message->status === 'sending';
                app(MessagingService::class)->finishInterruptedSend($message, $started ? 'pending' : 'failed', $started
                    ? 'The worker stopped before confirming whether WhatsApp received this message. Check its status before retrying.'
                    : 'The queue could not start this message. Retry the send after checking the worker.');
                $this->syncReport($message->refresh());
            }
            $this->removeUpload();
        });
    }

    private function syncReport(Message $message): void
    {
        if (! in_array($message->status, ['queued', 'sending'], true)) {
            $attributes = ['queue_processed_at' => now()];
            if ($message->status !== 'failed') {
                $attributes['queue_retry_data'] = null;
            }
            $message->forceFill($attributes)->saveQuietly();
        }
        if (! empty($message->meta['automation_session_id']) && ! in_array($message->status, ['queued', 'sending'], true)) {
            app(\App\Services\Automation\AutomationEngine::class)->notifyOutbound($message);
        }
        if (($message->meta['source'] ?? null) !== 'api_enquiry') {
            return;
        }

        $report = \App\Models\EnquiryApiLog::query()->where('message_id', $message->id)->where('source', 'enquiry')->first();
        if ($report) {
            \App\Services\ApiMessageTracking::finish($report, $message);
        }
    }

    private function removeUpload(): void
    {
        if ($this->filePath) {
            Storage::disk('local')->delete($this->filePath);
        }
    }
}
