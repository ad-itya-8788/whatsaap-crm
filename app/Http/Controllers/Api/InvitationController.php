<?php

// Ye Team page ke invitations aur join flow handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\InvitationEmailDelivery;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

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
    public function store(Request $request, InvitationEmailDelivery $delivery): JsonResponse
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

        $token = $this->newToken();
        $days = $data['expiresInDays'] ?? 7;
        $invitation = DB::transaction(function () use ($data, $days, $request, $token, $ownerId) {
            if (! empty($data['email'])) {
                User::query()->whereKey($ownerId)->lockForUpdate()->firstOrFail();
                abort_if(AccountInvitation::query()->pending()->where('email', $data['email'])->exists(),
                    409, 'This email already has a pending invitation. Resend it from the invitation list.');
            }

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

        $emailDelivery = null;
        if ($invitation->email) {
            $emailDelivery = Cache::lock($delivery->key($invitation).':lock', 120)
                ->get(fn () => $delivery->send($invitation, $token, $actor->name));
            if ($emailDelivery === false) {
                $emailDelivery = ['status' => 'processing', 'message' => 'An invitation email attempt is already in progress.'];
            }
        }

        return response()->json([
            'invitation' => $invitation,
            'path' => '/join/'.$token,
            'email_delivery' => $emailDelivery,
        ], 201)->header('Cache-Control', 'no-store');
    }

    // Selected invitation email par bhejta hai.
    public function sendEmail(Request $request, AccountInvitation $invitation, InvitationEmailDelivery $delivery): JsonResponse
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId && (int) $invitation->owner_id === (int) $ownerId, 404);
        $actor = $request->user();
        abort_unless($actor && ($actor->isOwner() || $actor->hasPermission('team', 'create')), 403);
        abort_unless($invitation->email && $invitation->invitee_name, 422, 'Add the invitee name and email before sending.');
        $data = $request->validate([
            'token' => ['nullable', 'string', 'size:43', 'regex:/\A[A-Za-z0-9_-]{43}\z/'],
        ]);
        $key = $delivery->key($invitation);
        $lock = Cache::lock($key.':lock', 120);
        if (! $lock->get()) {
            return response()->json(['message' => 'This invitation email is already being processed.'], 429)->header('Retry-After', '60');
        }

        try {
            $suppliedToken = $data['token'] ?? null;
            [$invitation, $token] = DB::transaction(function () use ($invitation, $suppliedToken, $key) {
                $pending = AccountInvitation::query()->pending()->whereKey($invitation->id)->lockForUpdate()->first();
                abort_unless($pending, 410, 'This invitation has expired or has already been used.');
                abort_if($suppliedToken && ! hash_equals($pending->token_hash, hash('sha256', $suppliedToken)), 404);
                abort_if(User::query()->where('email', $pending->email)->exists(), 409, 'This email already belongs to a team member.');
                abort_if(Cache::has($key), 429, 'Wait before resending this invitation email.', ['Retry-After' => '60']);

                $token = $suppliedToken ?? $this->newToken();
                if ($suppliedToken === null) {
                    $pending->update(['token_hash' => hash('sha256', $token)]);
                }

                return [$pending, $token];
            }, 3);

            $result = $delivery->send($invitation, $token, $actor->name);

            return response()->json($result + ['path' => '/join/'.$token],
                $result['status'] === 'accepted' ? 200 : 503)->header('Cache-Control', 'no-store');
        } finally {
            $lock->release();
        }
    }

    private function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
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
