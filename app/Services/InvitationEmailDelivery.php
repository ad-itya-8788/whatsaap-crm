<?php

namespace App\Services;

use App\Mail\TeamInvitationMail;
use App\Models\AccountInvitation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Throwable;

class InvitationEmailDelivery
{
    public function key(AccountInvitation $invitation): string
    {
        return 'invitation-email:'.$invitation->id;
    }

    public function send(AccountInvitation $invitation, string $token, string $inviter): array
    {
        if (! AccountInvitation::forOwner($invitation->owner_id)->pending()->whereKey($invitation->id)
            ->where('token_hash', hash('sha256', $token))->exists()) {
            return $this->failure($invitation, 'invite_link_inactive', 'The invitation link is no longer active.');
        }
        if (in_array(config('mail.default'), ['log', 'array', null], true)) {
            return $this->failure($invitation, 'mail_not_configured', 'Set the server mailer to a delivery transport.');
        }
        if (! filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL)) {
            return $this->failure($invitation, 'mail_sender_invalid', 'Set MAIL_FROM_ADDRESS to a valid, authorized sender address.');
        }

        $base = rtrim((string) config('app.url'), '/');
        if (! filter_var($base, FILTER_VALIDATE_URL) || ! in_array(parse_url($base, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return $this->failure($invitation, 'mail_invitation_url_invalid', 'Configure APP_URL with the public CRM URL before sending invitations.');
        }

        // Hold a short cooldown across requests, including ambiguous transport failures.
        if (! Cache::add($this->key($invitation), true, 60)) {
            return $this->failure($invitation, 'mail_cooldown', 'Wait before resending this invitation email.');
        }

        $url = $base.'/join/'.$token;
        try {
            $sent = Mail::to($invitation->email)->sendNow(new TeamInvitationMail(
                inviteeName: $invitation->invitee_name,
                inviteeEmail: $invitation->email,
                inviterName: $inviter,
                role: $invitation->role,
                invitationUrl: $url,
                expiresAt: $invitation->expires_at->format('M j, Y a	 g:i A'),
            ));
        } catch (Throwable $exception) {
            [$code, $message] = $this->classify($exception);

            return $this->failure($invitation, $code, $message, $exception);
        }
        if ($sent === null) {
            return $this->failure($invitation, 'mail_not_accepted', 'The mail transport did not confirm acceptance.');
        }

        Log::info('team.invitation.email_accepted', ['invitation_id' => $invitation->id]);

        return ['status' => 'accepted', 'message' => 'The mail provider accepted the invitation email.'];
    }

    private function classify(Throwable $exception): array
    {
        if ($exception instanceof UnsupportedSchemeException) {
            return ['mail_scheme_unsupported', 'The server SMTP scheme is invalid. Check MAIL_SCHEME.'];
        }
        if (! $exception instanceof TransportExceptionInterface) {
            return ['mail_send_failed', 'The invitation email could not be prepared. Check the application deployment and email template.'];
        }

        // Match provider diagnostics locally. Only fixed text and numeric SMTP codes leave this method.
        $message = strtolower($exception->getMessage());
        $code = (int) $exception->getCode();

        return match (true) {
            in_array($code, [534, 535], true), str_contains($message, 'failed to authenticate'), str_contains($message, 'authentication required') =>
                ['mail_authentication_failed', 'The mail server rejected authentication. Check the SMTP account credentials.'],
            str_contains($message, 'starttls'), str_contains($message, 'certificate'), str_contains($message, 'ssl operation') =>
                ['mail_tls_failed', 'The secure SMTP connection failed. Check the port, encryption and server certificates.'],
            str_contains($message, 'timed out'), str_contains($message, 'timeout') =>
                ['mail_timeout', 'The SMTP connection timed out. Check the host, port and outbound firewall.'],
            str_contains($message, 'connection could not be established'), str_contains($message, 'connection refused') =>
                ['mail_connection_failed', 'The application server could not reach SMTP. Check the host, port and outbound firewall.'],
            str_contains($message, 'sender address rejected'), str_contains($message, 'sender verify'), str_contains($message, 'from address') =>
                ['mail_sender_rejected', 'The mail server rejected the sender. Check MAIL_FROM_ADDRESS and sender authorization.'],
            $code >= 500 && $code <= 599 =>
                ['mail_rejected', 'The mail server rejected the invitation. Check the mail provider logs.'],
            default => ['mail_transport_failed', 'The mail transport could not confirm acceptance. Check the mail provider logs before retrying.'],
        };
    }

    private function failure(AccountInvitation $invitation, string $code, string $message, ?Throwable $exception = null): array
    {
        $smtpCode = $exception instanceof TransportExceptionInterface ? (int) $exception->getCode() : 0;
        $smtpCode = $smtpCode >= 400 && $smtpCode <= 599 ? $smtpCode : null;
        Log::warning('team.invitation.email_send_failed', [
            'invitation_id' => $invitation->id,
            'reason' => $code,
            'smtp_code' => $smtpCode,
            'exception_type' => $exception ? $exception::class : null,
        ]);

        return ['status' => 'failed', 'code' => $code, 'message' => $message, 'smtp_code' => $smtpCode];
    }
}
