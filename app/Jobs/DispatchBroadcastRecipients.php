<?php

namespace App\Jobs;

use App\Models\Broadcast;
use App\Services\BroadcastService;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class DispatchBroadcastRecipients implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [2, 10, 30];

    public function __construct(
        public int $broadcastId,
        public int $ownerId,
    ) {}

    public function handle(BroadcastService $broadcasts): void
    {
        try {
            AccountContext::runFor($this->ownerId, function () use ($broadcasts): void {
                $broadcast = Broadcast::query()
                    ->where('owner_id', $this->ownerId)
                    ->find($this->broadcastId);
                if (! $broadcast || ! in_array($broadcast->status, ['queued', 'sending'], true)) {
                    return;
                }

                $broadcasts->dispatchRecipients($broadcast);
            });
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function failed(Throwable $error): void
    {
        try {
            AccountContext::runFor($this->ownerId, function () use ($error): void {
                $broadcast = Broadcast::query()
                    ->where('owner_id', $this->ownerId)
                    ->whereKey($this->broadcastId)
                    ->whereIn('status', ['queued', 'sending'])
                    ->first();
                if ($broadcast) {
                    $broadcast->update([
                        'status' => 'stalled',
                        'last_error' => 'Recipient queue expansion failed: '.$error->getMessage(),
                    ]);
                }
            });
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
