<?php

// Ye profile, avatar, password, sessions aur Inbox preferences handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AccountContext;
use App\Support\SessionUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class SettingsController extends Controller
{
    // Profile avatar access karwata hai.
    public function avatar(int $member)
    {
        $user = \App\Models\User::query()->inWorkspace(AccountContext::currentOwnerId())->findOrFail($member);
        $path = $user->getRawOriginal('avatar_url');
        abort_unless(is_string($path) && preg_match('~\A(?:private-avatars/[0-9]+/[0-9]+|avatars)/[a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp|gif)\z~i', $path), 404);

        $disk = Storage::disk('local');
        if (! $disk->exists($path) && str_starts_with($path, 'avatars/')) {
            $disk = Storage::disk('public');
        }
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, ['X-Content-Type-Options' => 'nosniff']);
    }

    // Current user ka profile update karta hai.
    public function updateProfile(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($request->user()->id)],
                'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:2048'],
                'remove_avatar' => ['nullable', 'boolean'],
            ]);

            $user = $request->user();

            $oldPath = $user->getRawOriginal('avatar_url');
            if ($request->boolean('remove_avatar')) {
                $data['avatar_url'] = null;
            }

            if ($request->hasFile('avatar')) {
                $directory = 'private-avatars/'.AccountContext::currentOwnerId().'/'.$user->id;
                $data['avatar_url'] = $request->file('avatar')->store($directory, 'local');
                abort_unless($data['avatar_url'], 503);
            }

            $user->update($data);
            if (array_key_exists('avatar_url', $data) && $oldPath) {
                Storage::disk('local')->delete($oldPath);
                if (str_starts_with($oldPath, 'avatars/')) {
                    Storage::disk('public')->delete($oldPath);
                }
            }

            return response()->json(['user' => SessionUser::payload($user)]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Current user ka password badalta hai.
    public function updatePassword(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'current_password' => ['required', 'string'],
                'password' => ['required', 'confirmed', Password::defaults()],
            ]);

            $user = $request->user();
            if (! Hash::check($data['current_password'], $user->password)) {
                return response()->json(['message' => 'The current password is incorrect.'], 422);
            }

            $user->update(['password' => Hash::make($data['password'])]);
            $this->destroyOtherSessions($request);

            return response()->json(['ok' => true]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Current user ke active sessions fetch karta hai.
    public function sessions(Request $request): JsonResponse
    {
        try {
            $currentId = $request->hasSession() ? $request->session()->getId() : null;

            return response()->json([
                'sessions' => DB::table('sessions')
                    ->where('user_id', $request->user()->id)
                    ->get()
                    ->map(fn ($session) => [
                        'id' => $session->id,
                        'current' => $session->id === $currentId,
                        'ip_address' => $session->ip_address,
                        'user_agent' => $session->user_agent,
                        'last_activity' => $session->last_activity,
                    ]),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Current session ke alawa doosre sessions revoke karke count deta hai.
    public function destroySessions(Request $request): JsonResponse
    {
        try {
            $deleted = $this->destroyOtherSessions($request);

            return response()->json(['deleted' => $deleted]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Workspace ki Inbox preferences fetch karta hai.
    public function inboxSettings(): JsonResponse
    {
        try {
            $raw = DB::table('crm_settings')->where('owner_id', AccountContext::currentOwnerId())->where('key', 'reply_target_minutes')->value('value');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;

            return response()->json([
                'reply_target_minutes' => is_numeric($decoded) ? (int) $decoded : 5,
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Workspace ki Inbox preferences update karta hai.
    public function updateInboxSettings(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'reply_target_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            ]);

            DB::table('crm_settings')->updateOrInsert(
                ['owner_id' => AccountContext::currentOwnerId(), 'key' => 'reply_target_minutes'],
                ['value' => json_encode((int) $data['reply_target_minutes']), 'updated_at' => now()]
            );

            return response()->json(['reply_target_minutes' => (int) $data['reply_target_minutes']]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Current session chhodkar baaki sessions revoke karta hai.
    private function destroyOtherSessions(Request $request): int
    {
        try {
            $user = $request->user();
            $token = $user->currentAccessToken();

            return DB::table('sessions')
                ->where('user_id', $user->id)
                ->when($request->hasSession(), fn ($query) => $query->where('id', '!=', $request->session()->getId()))
                ->delete()
                + $user->tokens()->where('name', 'mobile-session')
                    ->when($token instanceof \Laravel\Sanctum\PersonalAccessToken, fn ($query) => $query->whereKeyNot($token->getKey()))
                    ->delete();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
