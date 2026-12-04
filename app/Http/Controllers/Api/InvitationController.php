<?php

// Ye team invites banana, verify karna, accept karna aur revoke karna handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class InvitationController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            return response()->json(AccountInvitation::query()->pending()->latest('id')->paginate(15));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $ownerId = AccountContext::currentOwnerId();
            abort_unless($ownerId, 403);

            $data = $request->validate([
                'role' => ['required', 'string', 'max:255'],
                'label' => ['nullable', 'string', 'max:80'],
                'expiresInDays' => ['sometimes', 'integer', 'min:1', 'max:365'],
            ]);

            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $days = $data['expiresInDays'] ?? 7;
            $invitation = DB::transaction(function () use ($data, $days, $request, $token, $ownerId) {
                abort_unless(Role::query()->visibleTo($ownerId)
                    ->where('slug', $data['role'])
                    ->where('slug', '!=', 'owner')
                    ->lockForUpdate()->first(), 422);

                return AccountInvitation::create([
                    'owner_id' => $ownerId,
                    'role' => $data['role'],
                    'label' => $data['label'] ?? null,
                    'expires_at' => now()->addDays($days),
                    'created_by' => $request->user()->id,
                    'token_hash' => hash('sha256', $token),
                ]);
            }, 3);

            return response()->json([
                'invitation' => $invitation,
                'path' => '/join/'.$token,
            ], 201)->header('Cache-Control', 'no-store');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function destroy(AccountInvitation $invitation): Response
    {
        try {
            abort_unless(AccountInvitation::query()->pending()->whereKey($invitation->id)->delete(), 404);

            return response()->noContent();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function peek(string $token): JsonResponse
    {
        try {
            $invitation = AccountInvitation::withoutGlobalScope('account')->pending()
                ->where('token_hash', hash('sha256', $token))
                ->first(['role', 'expires_at']);
            abort_unless($invitation, 404, 'This invitation has expired, was revoked, or has already been used.');

            return response()->json($invitation)->header('Cache-Control', 'no-store');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function redeem(Request $request, string $token): JsonResponse
    {
        try {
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
                    $owner = $invitation->owner_id ? User::query()->find($invitation->owner_id) : null;
                    abort_unless($owner?->is_active && $owner->isOwner(), 410, 'The invitation account is no longer available.');
                    $role = Role::query()->visibleTo((int) $invitation->owner_id)
                        ->where('slug', $invitation->role)
                        ->where('slug', '!=', 'owner')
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
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
