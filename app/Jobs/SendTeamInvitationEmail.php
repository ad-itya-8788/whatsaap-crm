<?php

// Ye job team invitation email background mein bhejne ke liye hai.

namespace App\Jobs;

use App\Models\AccountInvitation;
use App\Services\InvitationEmailDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class SendTeamInvitationEmail implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    // Keep these fields compatible with invitations already in the queue.
    public function __construct(
        public int $invitationId,
        public string $inviteeName,
        public string $inviteeEmail,
        public string $inviterName,
        public string $role,
        public string $invitationUrl,
        public string $expiresAt,
    ) {}

    public function handle(InvitationEmailDelivery $delivery): void
    {
        $path = parse_url($this->invitationUrl, PHP_URL_PATH);
        if (! is_string($path) || ! preg_match('~/join/([A-Za-z0-9_-]{43})$~D', $path, $matches)) {
            return;
        }
        $invitation = AccountInvitation::withoutGlobalScope('account')->pending()
            ->whereKey($this->invitationId)
            ->where('email', $this->inviteeEmail)
            ->where('token_hash', hash('sha256', $matches[1]))->first();
        if (! $invitation) {
            return;
        }
        $lock = Cache::lock($delivery->key($invitation).':lock', 120);
        if (! $lock->get()) {
            return;
        }
        try {
            $result = $delivery->send($invitation, $matches[1], $this->inviterName);
            if ($result['status'] === 'failed' && $result['code'] !== 'mail_cooldown') {
                $this->fail(new \RuntimeException('Invitation email failed ('.$result['code'].').'));
            }
        } finally {
            $lock->release();
        }
    }
}
