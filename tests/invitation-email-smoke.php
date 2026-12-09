<?php

use App\Models\AccountInvitation;
use App\Models\Role;
use App\Models\User;
use App\Services\InvitationEmailDelivery;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\RawMessage;

require __DIR__.'/api-integration-smoke.php';

Role::firstOrCreate(['slug' => 'agent'], ['name' => 'Agent', 'is_active' => true, 'module_access' => []]);
config([
    'app.url' => 'http://localhost',
    'mail.default' => 'invitation_test',
    'mail.mailers.invitation_test' => ['transport' => 'array'],
    'mail.from.address' => 'crm@example.test',
]);
$path = '/api/app/invitations';
$transport = Mail::mailer()->getSymfonyTransport();
$data = ['role' => 'agent', 'invitee_name' => 'Test Recipient', 'email' => 'invite@example.test', 'expiresInDays' => 7];

$created = $visit($a, 'POST', $path, $data);
check($created->getStatusCode() === 201, 'Invitation create failed: '.$created->getContent());
$first = $json($created);
$id = $first['invitation']['id'];
$token = basename($first['path']);
$sendPath = "{$path}/{$id}/send-email";
$peek = fn (string $token) => $visit(null, 'GET', "/api/invitations/{$token}/peek");
check($first['email_delivery']['status'] === 'accepted' && $transport->messages()->count() === 1, 'Creation skipped mail or dispatched more than once.');
check($transport->messages()->first()->getOriginalMessage()->getHtmlBody() !== null
    && str_contains($transport->messages()->first()->getOriginalMessage()->getHtmlBody(), '/join/'.$token), 'Mailable view or join URL is missing.');
check($peek($token)->getStatusCode() === 200, 'Manually copied join token failed.');
check($visit($a, 'POST', $path, $data)->getStatusCode() === 409, 'Duplicate pending invitation was created.');
check($visit($a, 'POST', $sendPath, ['token' => $token])->getStatusCode() === 429 && $transport->messages()->count() === 1, 'Duplicate immediate mail attempt was accepted.');
check(in_array($visit($b, 'POST', $sendPath)->getStatusCode(), [403, 404], true), 'Cross-workspace resend succeeded.');

$invitation = AccountInvitation::withoutGlobalScopes()->findOrFail($id);
$key = $app->make(InvitationEmailDelivery::class)->key($invitation);
$expiry = $invitation->expires_at->toISOString();
Cache::forget($key);
$resent = $visit($a, 'POST', $sendPath);
check($resent->getStatusCode() === 200 && $transport->messages()->count() === 2, 'Tokenless resend failed.');
$newToken = basename($json($resent)['path']);
check($newToken !== $token && $peek($token)->getStatusCode() === 404 && $peek($newToken)->getStatusCode() === 200, 'Resend did not rotate the token.');
check($invitation->refresh()->expires_at->toISOString() === $expiry && AccountInvitation::withoutGlobalScopes()->where('email', $data['email'])->count() === 1,
    'Resend changed the expiration or created another invitation.');
Cache::forget($key);
$retry = $visit($a, 'POST', $sendPath, ['token' => $newToken]);
check($retry->getStatusCode() === 200 && basename($json($retry)['path']) === $newToken, 'Resend with original token rotated it.');

Mail::extend('invitation_rejection', fn () => new class extends ArrayTransport
{
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        throw new TransportException('SMTP credential SECRET-FIXTURE rejected', 535);
    }
});
config(['mail.default' => 'invitation_failure', 'mail.mailers.invitation_failure.transport' => 'invitation_rejection']);
$failed = $visit($a, 'POST', $path, ['email' => 'failed@example.test'] + $data);
$failedData = $json($failed);
check($failed->getStatusCode() === 201 && $failedData['email_delivery']['code'] === 'mail_authentication_failed'
    && $failedData['email_delivery']['smtp_code'] === 535 && ! str_contains($failed->getContent(), 'SECRET-FIXTURE'),
    'Failure incorrectly claimed success or leaked raw SMTP data.');
check($peek(basename($failedData['path']))->getStatusCode() === 200, 'SMTP failure invalidated the manually copied link.');

$failedInvitation = AccountInvitation::withoutGlobalScopes()->findOrFail($failedData['invitation']['id']);
Cache::forget($app->make(InvitationEmailDelivery::class)->key($failedInvitation));
$failedResend = $visit($a, 'POST', "{$path}/{$failedInvitation->id}/send-email");
$failedResendData = $json($failedResend);
check($failedResend->getStatusCode() === 503 && $failedResendData['smtp_code'] === 535
    && $peek(basename($failedResendData['path']))->getStatusCode() === 200
    && $peek(basename($failedData['path']))->getStatusCode() === 404, 'Failure on resend did not return the current usable manual link.');

config(['mail.default' => 'invitation_test']);
$linkOnly = $visit($a, 'POST', $path, ['role' => 'agent']);
check($linkOnly->getStatusCode() === 201 && $json($linkOnly)['email_delivery'] === null, 'Link-only invitations attempted mail.');
Illuminate\Support\Carbon::setTestNow(now()->addSeconds(61));
$invitation->update(['expires_at' => now()->subSecond()]);
check($peek($newToken)->getStatusCode() === 404 && $visit($a, 'POST', $sendPath)->getStatusCode() === 410, 'Expired invitation can still be used.');
check(! User::query()->where('email', $data['email'])->exists(), 'Invite created a team account before acceptance.');

$joinToken = basename($json($linkOnly)['path']);
$join = "/api/invitations/{$joinToken}/redeem";
$member = ['name' => 'Fixture Member', 'email' => 'joined@example.test',
    'password' => 'FixturePass-123!', 'password_confirmation' => 'FixturePass-123!'];
$headers = ['HTTP_ORIGIN' => 'http://localhost'];
$joined = $visit(null, 'POST', $join, $member, $headers);
check($joined->getStatusCode() === 201, 'Invitation redemption failed: '.$joined->getContent());
check($visit(null, 'POST', $join, $member, $headers)->getStatusCode() >= 400
    && User::query()->where('email', $member['email'])->count() === 1, 'Invitation created a duplicate account.');
$priorMessages = $transport->messages()->count();
$reset = $visit(null, 'POST', '/api/forgot-password', ['email' => $a->email]);
check($reset->getStatusCode() === 200 && $transport->messages()->count() === $priorMessages + 1, 'Password reset did not use the configured mail transport.');

echo "Invitation creation, rendered email, resend, expiry, workspace isolation and sanitized failure checks passed.\n";
