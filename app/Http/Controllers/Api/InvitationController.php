<?php

// Ye Team page ke invitations aur join flow handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendTeamInvitationEmail;
use App\Mail\TeamInvitationMail;
use App\Models\AccountInvitation;
use App\Models\User;
use App\Models\Role;
use App\Support\AccountContext;
use App\Support\SessionUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class InvitationController extends Controller
{
    // Workspace invitations fetch karta hai.
    public function index(): JsonResponse
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId, 403);
        $user = request()->user();
        abort_unless($user && ($user->isOwner() || $user->hasPermission('team', 'manage')), 403);
        return response()->json(AccountInvitation::query()->pending()->latest('id')->paginate(15));
    }

    // Team join karne ke liye invitation banata hai.
    public function store(Request $request): JsonResponse
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId, 403);
        $actor = $request->user();
        abort_unless($actor && ($actor->isOwner() || $actor->hasPermission('team', 'create')), 403);

        $data = $request->validate([
            'role' => ['required', 'string', 'max:255'],
            'label' => ['nullable', 'string', 'max:80'],
            'invitee_name' => ['nullable', 'required_with:email', 'string', 'max:120'],
            'email' => ['nullable', 'required_with:invitee_name', 'email', 'max:255', Rule::unique('users', 'email')],
            'expiresInDays' => ['sometimes', 'integer', 'min:1', 'max:365'],
        ]);
        if (isset($data['email'])) {
            $data['email'] = mb_strtolower(trim($data['email']));
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $days = $data['expiresInDays'] ?? 7;
        $invitation = DB::transaction(function () use ($data, $days, $request, $token, $ownerId) {
            abort_unless(Role::query()
                ->whereNull('owner_id')
                ->where('is_active', true)
                ->whereNotIn('slug', ['owner', 'super_admin'])
                ->where('slug', $data['role'])
                ->lockForUpdate()->first(), 422, 'Select a valid role for this workspace.');

            return AccountInvitation::create([
                'owner_id' => $ownerId,
                'role' => $data['role'],
                'label' => $data['label'] ?? null,
                'invitee_name' => $data['invitee_name'] ?? null,
                'email' => $data['email'] ?? null,
                'expires_at' => now()->addDays($days),
                'created_by' => $request->user()->id,
                'token_hash' => hash('sha256', $token),
            ]);
        }, 3);

        return response()->json([
            'invitation' => $invitation,
            'path' => '/join/'.$token,
        ], 201)->header('Cache-Control', 'no-store');
    }

    // Selected invitation email par bhejta hai.
    public function sendEmail(Request $request, AccountInvitation $invitation): JsonResponse
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId && (int) $invitation->owner_id === (int) $ownerId, 404);
        $actor = $request->user();
        abort_unless($actor && ($actor->isOwner() || $actor->hasPermission('team', 'create')), 403);
        abort_unless($invitation->email && $invitation->invitee_name, 422, 'Add the invitee name and email before sending.');
        abort_if(config('mail.default') === 'log', 503, 'Email delivery is not configured. Set MAIL_MAILER to smtp or another delivery service.');

        $data = $request->validate([
            'token' => ['required', 'string', 'size:43', 'regex:/\A[A-Za-z0-9_-]{43}\z/'],
        ]);
        abort_unless(hash_equals($invitation->token_hash, hash('sha256', $data['token'])), 404);
        abort_unless(
            AccountInvitation::query()->pending()->whereKey($invitation->getKey())->exists(),
            410,
            'This invitation has expired or has already been used.',
        );

        $invitationUrl = rtrim((string) config('app.url'), '/').'/join/'.$data['token'];
        try {
            Bus::dispatch(new SendTeamInvitationEmail(
                (int) $invitation->id,
                $invitation->invitee_name,
                $invitation->email,
                $actor->name,
                $invitation->role,
                $invitationUrl,
                $invitation->expires_at->format('M j, Y \a\t g:i A'),
            ));
        } catch (Throwable $exception) {
            Log::error('team.invitation.email_queue_failed', [
                'invitation_id' => $invitation->id,
                'exception_type' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Invitation email could not be queued. Please try again.'], 503);
        }

        Log::info('team.invitation.email_queued', [
            'invitation_id' => $invitation->id,
        ]);

        return response()->json(['message' => 'Invitation email queued for delivery.'], 202);
    }

    // Selected invitation revoke karta hai.
    public function destroy(AccountInvitation $invitation): Response
    {
        $user = request()->user();
        abort_unless($user && ($user->isOwner() || $user->hasPermission('team', 'delete')), 403);
        abort_unless(AccountInvitation::query()->pending()->whereKey($invitation->id)->delete(), 404);

        return response()->noContent();
    }

    // Join form ke liye invitation details validate karta hai.
    public function peek(string $token): JsonResponse
    {
        $invitation = AccountInvitation::withoutGlobalScope('account')->pending()
            ->where('token_hash', hash('sha256', $token))
            ->first(['role', 'expires_at', 'invitee_name', 'email']);
        abort_unless($invitation, 404, 'This invitation has expired, was revoked, or has already been used.');

        return response()->json($invitation)->header('Cache-Control', 'no-store');
    }

    // Invitation accept karke member account setup karta hai.
    public function redeem(Request $request, string $token): JsonResponse
    {
        abort_unless($request->hasSession(), 419, 'Open this invitation in the CRM to continue.');
        abort_if(Auth::guard('web')->check(), 409, 'Sign out before accepting an invitation.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        try {
            $user = DB::transaction(function () use ($data, $token) {
                $invitation = AccountInvitation::withoutGlobalScope('account')->pending()
                    ->where('token_hash', hash('sha256', $token))
                    ->lockForUpdate()->first();
                abort_unless($invitation && $invitation->expires_at->isFuture(), 404, 'This invitation has expired, was revoked, or has already been used.');

                $email = strtolower($data['email']);
                if (User::query()->where('email', $email)->exists()) {
                    throw ValidationException::withMessages(['email' => 'This email address already belongs to a team member.']);
                }
                if ($invitation->email && ! hash_equals(mb_strtolower($invitation->email), $email)) {
                    throw ValidationException::withMessages(['email' => 'This invitation was sent to a different email address.']);
                }
                $owner = $invitation->owner_id ? User::query()->find($invitation->owner_id) : null;
                abort_unless($owner?->is_active && $owner->isOwner(), 410, 'The invitation account is no longer available.');
                $role = Role::query()->whereNull('owner_id')->where('is_active', true)
                    ->where('slug', $invitation->role)
                    ->whereNotIn('slug', ['owner', 'super_admin'])
                    ->lockForUpdate()->first();
                abort_unless($role, 410, 'The invitation role is no longer available.');
                $user = User::create([
                    'owner_id' => $invitation->owner_id,
                    'name' => $data['name'],
                    'email' => $email,
                    'password' => Hash::make($data['password']),
                    'role_id' => $role->id,
                    'is_active' => true,
                ]);
                $invitation->update(['accepted_by' => $user->id, 'accepted_at' => now()]);

                return $user;
            }, 3);
        } catch (UniqueConstraintViolationException $caughtException) {
            \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);
            throw ValidationException::withMessages(['email' => 'This email address already belongs to a team member.']);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['user' => SessionUser::payload($user)], 201);
    }
}
