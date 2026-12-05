<?php

// Ye job team invitation email background mein bhejne ke liye hai.

namespace App\Jobs;

use App\Mail\TeamInvitationMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendTeamInvitationEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public int $invitationId,
        public string $inviteeName,
        public string $inviteeEmail,
        public string $inviterName,
        public string $role,
        public string $invitationUrl,
        public string $expiresAt,
    ) {}

    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(): void
    {
        Log::info('team.invitation.email_attempt_started', [
            'invitation_id' => $this->invitationId,
            'attempt' => $this->attempts(),
        ]);

        try {
            Mail::to($this->inviteeEmail)->send(new TeamInvitationMail(
                inviteeName: $this->inviteeName,
                inviteeEmail: $this->inviteeEmail,
                inviterName: $this->inviterName,
                role: $this->role,
                invitationUrl: $this->invitationUrl,
                expiresAt: $this->expiresAt,
            ));
        } catch (Throwable $exception) {
            Log::warning('team.invitation.email_attempt_failed', [
                'invitation_id' => $this->invitationId,
                'attempt' => $this->attempts(),
                'exception_type' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        Log::info('team.invitation.email_sent', [
            'invitation_id' => $this->invitationId,
        ]);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('team.invitation.email_delivery_failed', [
            'invitation_id' => $this->invitationId,
            'max_attempts' => $this->tries,
            'exception_type' => $exception::class,
            'exception_message' => $exception->getMessage(),
        ]);
    }
}
