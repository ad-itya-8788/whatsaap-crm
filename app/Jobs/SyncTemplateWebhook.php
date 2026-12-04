<?php

// Ye file Meta webhook se template updates sync karna ke liye hai.

namespace App\Jobs;

use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\TemplateLifecycleService;
use App\Support\AccountContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Applies Meta template lifecycle webhook events off the webhook hot path so
 * slow template fetches never delay message delivery or the webhook response.
 */
class SyncTemplateWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public int $ownerId,
        public int $connectionId,
        public string $field,
        public array $value,
    ) {
        $queue = config('queue.default');
        if ($queue) {
            $this->onQueue($queue);
        }
    }

    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(TemplateLifecycleService $templates): void
    {
        $owner = User::find($this->ownerId);
        if (! $owner?->is_active || ! $owner->isOwner()) {
            return;
        }

        AccountContext::runFor($this->ownerId, function () use ($templates): void {
            $config = WhatsappConfig::find($this->connectionId);
            if (! $config || (int) $config->owner_id !== $this->ownerId || $config->status !== 'connected') {
                return;
            }

            try {
                $templates->syncFromWebhook($config, $this->field, $this->value);
            } catch (\Throwable $error) {
                Log::warning('whatsapp.template.webhook_sync_failed', [
                    'owner_id' => $this->ownerId,
                    'field' => $this->field,
                    'exception_type' => $error::class,
                ]);
                throw $error;
            }
        });
    }
}
