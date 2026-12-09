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

            if (! Message::whereKey($message->id)->where('status', 'queued')->update(['status' => 'sending'])) {
                return;
            }

            $owner = User::find($this->ownerId);
            if (! $owner?->is_active || ! $owner->isOwner()) {
                $messaging->finishInterruptedSend($message, 'failed', 'The workspace is no longer active.');
                $this->removeUpload();
                return;
            }

            $file = null;
            if ($this->filePath) {
                $path = Storage::disk('local')->path($this->filePath);
                if (! is_file($path) || ! is_readable($path)) {
                    $messaging->finishInterruptedSend($message, 'failed', 'The queued attachment is unavailable. Attach it again to retry.');
                    $this->removeUpload();
                    return;
                }
                $file = new UploadedFile($path, $message->filename ?: 'attachment', $message->media_type, null, true);
            }

            $messaging->deliverQueued($message->refresh(), $this->connectionId, $this->templateId, $this->phone, $this->data, $file);
            $this->removeUpload();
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
            }
            $this->removeUpload();
        });
    }

    private function removeUpload(): void
    {
        if ($this->filePath) {
            Storage::disk('local')->delete($this->filePath);
        }
    }
}
