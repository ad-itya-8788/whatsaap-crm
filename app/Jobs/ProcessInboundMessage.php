<?php

// Ye file incoming media, AI reply aur realtime retry process karna ke liye hai.

namespace App\Jobs;

use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\AiAutoReplyService;
use App\Services\InboundMediaMirror;
use App\Services\RealtimeBroadcaster;
use App\Support\AccountContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ProcessInboundMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public int $messageId,
        public int $ownerId,
        public int $connectionId,
        public string $phoneNumberId,
        public bool $autoReply,
        public bool $mirror,
        public bool $retryRealtime,
    ) {}

    public function handle(AiAutoReplyService $ai, InboundMediaMirror $media, RealtimeBroadcaster $realtime): void
    {
        $owner = User::find($this->ownerId);
        if (! $owner?->is_active || ! $owner->isOwner()) {
            return;
        }

        AccountContext::runFor($this->ownerId, function () use ($ai, $media, $realtime): void {
            $connection = WhatsappConfig::where('phone_number_id', $this->phoneNumberId)
                ->where('status', 'connected')->find($this->connectionId);
            $message = Message::where('sender_type', 'customer')->find($this->messageId);

            if (! $connection || ! $message || ($message->meta['phone_number_id'] ?? null) !== $this->phoneNumberId) {
                return;
            }

            Log::info('whatsapp.inbound.job_started', [
                'message_id' => $this->messageId, 'owner_id' => $this->ownerId, 'connection_id' => $this->connectionId,
            ]);
            if ($this->retryRealtime) {
                $realtime->messageCreated($message);
            }
            if ($this->mirror && $connection->mirror_inbound_media !== false) {
                $media->store($message, $connection);
            }
            if ($this->autoReply) {
                $ai->dispatch($message);
            }
        });
    }
}
