<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\AiAutoReplyService;
use App\Services\Automation\AutomationEngine;
use App\Support\AccountContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunAutomation implements ShouldQueue
{
    use Queueable;

    public int $tries = 12;
    public int $timeout = 45;
    public array $backoff = [3, 10, 30];

    public function __construct(
        public int $owner,
        public int $conversation,
        public int $whatsappConnection,
        public ?int $inbound = null,
        public ?int $session = null,
        public ?int $step = null,
        public bool $allowAi = false,
    ) {}

    public function handle(AutomationEngine $engine, AiAutoReplyService $ai): void
    {
        $owner = User::find($this->owner);
        if (! $owner?->is_active || ! $owner->isOwner()) {
            return;
        }

        AccountContext::runFor($this->owner, function () use ($engine, $ai, $owner): void {
            $result = $engine->run($this, $owner);
            if ($result === 'busy') {
                $this->release(4);
            } elseif ($result === 'unmatched' && $this->allowAi && $this->inbound) {
                $message = \App\Models\Message::find($this->inbound);
                if ($message) {
                    $ai->dispatch($message);
                }
            }
        });
    }

    public function failed(Throwable $error): void
    {
        AccountContext::runFor($this->owner, fn () => app(AutomationEngine::class)->jobFailed($this));
    }
}
