<?php

namespace App\Jobs;

use App\Services\InboundMediaMirror;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

class DeleteMessageAttachment implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(public ?int $ownerId, public int|string $messageId) {}

    public function handle(InboundMediaMirror $media): void
    {
        if (! $media->deleteStoredCopies($this->ownerId, $this->messageId)) {
            throw new RuntimeException('Could not delete the stored message attachment.');
        }
    }
}
