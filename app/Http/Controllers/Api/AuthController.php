<?php

// Ye login, registration, logout, signed-in user ki details aur password reset handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use App\Support\SessionUser;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuthController extends Controller
{
    public function mobileLogin(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $guard = Auth::guard('web');
        if (! $guard->once($credentials)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $user = $guard->user();
        abort_unless($user->is_active, 403, 'This account has been deactivated.');
        AccountContext::resolve($user);

        $payload = SessionUser::payload($user);
        abort_if($payload['is_super_admin'] || ! $payload['account_owner_id']
            || ! collect($payload['permissions'])->contains(fn ($actions) => in_array('view', $actions, true)),
            403, 'This app requires an Owner or workspace member with module access.');

        $token = $user->createToken('mobile-session', expiresAt: now()->addDays(60));

        return response()->json(['user' => $payload, 'token' => $token->plainTextToken])
            ->header('Cache-Control', 'private, no-store');
    }

    // Credentials verify karke user ko sign in karta hai.
    public function login(Request $request)
    {
        try {
            abort_unless($request->hasSession(), 419, 'Open the CRM to sign in.');
            $credentials = $request->validate([
                'email' => ['required', 'string', 'email'],
                'password' => ['required', 'string'],
            ]);

            if (! Auth::attempt($credentials, $request->boolean('remember'))) {
                throw ValidationException::withMessages([
                    'email' => ['The provided credentials are incorrect.'],
                ]);
            }

            $user = $request->user();

            if (! $user->is_active) {
                Auth::logout();

                throw ValidationException::withMessages([
                    'email' => ['This account has been deactivated. Contact an administrator.'],
                ]);
            }

            try {
                AccountContext::resolve($user);
            } catch (HttpException) {
                Auth::logout();

                throw ValidationException::withMessages([
                    'email' => ['This account has been deactivated. Contact an administrator.'],
                ]);
            }

            $request->session()->regenerate();

            return response()->json(['user' => SessionUser::payload($request->user())])->header('Cache-Control', 'private, no-store');
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Naya workspace account register karta hai.
    public function register(Request $request)
    {
        try {
            abort_unless($request->hasSession(), 419, 'Open the CRM to create an account.');
            abort_if($request->user(), 409, 'Sign out before creating a new account.');

            $request->merge([
                'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
                'business_name' => is_string($request->input('business_name')) ? trim($request->input('business_name')) : $request->input('business_name'),
                'email' => is_string($request->input('email')) ? Str::lower(trim($request->input('email'))) : $request->input('email'),
            ]);

            $validated = $request->validate([
                'name' => ['required', 'string', 'max:120'],
                'business_name' => ['required', 'string', 'max:120'],
                'terms' => ['accepted'],
                'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
                'password' => ['required', 'confirmed', 'max:72', PasswordRule::min(8)->letters()->numbers()],
            ]);

            if (strlen($validated['password']) > 72) {
                throw ValidationException::withMessages(['password' => 'The password is too long.']);
            }

            \App\Services\PlatformPermissionBootstrap::sync();
            $ownerRole = Role::query()->whereNull('owner_id')->where('slug', 'owner')->where('is_active', true)->firstOrFail();

            try {
                $user = DB::transaction(function () use ($validated, $ownerRole) {
                    $user = new User([
                        'name' => $validated['name'],
                        'email' => $validated['email'],
                        'password' => $validated['password'],
                        'role_id' => $ownerRole->id,
                        'owner_id' => null,
                        'is_active' => true,
                    ]);
                    $user->forceFill(['signup_terms_accepted_at' => now()])->save();

                    $organization = \App\Models\Organization::create([
                        'owner_user_id' => $user->id,
                        'name' => trim($validated['business_name']),
                        'status' => \App\Models\Organization::STATUS_ACTIVE,
                    ]);
                    $now = now();
                    $grants = \App\Services\PermissionCatalog::definitions()->map(fn ($permission) => [
                        'organization_id' => $organization->id,
                        'permission_definition_id' => $permission->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all();
                    if ($grants !== []) {
                        DB::table('organization_module_entitlements')->insert($grants);
                    }

                    DB::afterCommit(static function () use ($user): void {
                        try {
                            \App\Jobs\SendSignupWelcomeEmail::dispatch((int) $user->id);
                        } catch (\Throwable $exception) {
                            BackendExceptionLog::write($exception, 'signup.welcome.enqueue');
                        }
                    });

                    return $user;
                });
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages([
                    'email' => ['An account with this email already exists.'],
                ]);
            }

            Auth::guard('web')->login($user);
            AccountContext::resolve($user);
            $request->session()->regenerate();

            $verificationSent = false;
            try {
                $user->sendEmailVerificationNotification();
                $verificationSent = true;
            } catch (\Throwable $exception) {
                BackendExceptionLog::write($exception, __METHOD__);
            }

            return response()->json([
                'user' => SessionUser::payload($user),
                'verification_sent' => $verificationSent,
            ], 201);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Current user ko sign out karta hai.
    public function logout(Request $request)
    {
        try {
            $token = $request->user()?->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();

                return response()->noContent();
            }

            abort_unless($request->hasSession(), 419, 'Open the CRM to sign out.');
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->noContent();
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Signed-in user ki details deta hai.
    public function user(Request $request)
    {
        try {
            return response()->json(['user' => SessionUser::payload($request->user())])->header('Cache-Control', 'private, no-store');
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Password reset link request karta hai.
    public function forgotPassword(Request $request)
    {
        try {
            $request->validate(['email' => ['required', 'email']]);
            if (! in_array(config('mail.default'), ['log', 'array'], true)) {
                try {
                    Password::sendResetLink($request->only('email'));
                } catch (\Symfony\Component\Mailer\Exception\ExceptionInterface $exception) {
                    BackendExceptionLog::write($exception, __METHOD__);
                }
            }

            return response()->json(['status' => 'If the email belongs to an account and email delivery is available, you should receive a reset link.']);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Reset token verify karke password badalta hai.
    public function resetPassword(Request $request)
    {
        try {
            $request->validate([
                'token' => ['required'],
                'email' => ['required', 'email'],
                'password' => ['required', 'confirmed', PasswordRule::defaults()],
            ]);

            $status = Password::reset(
                $request->only('email', 'password', 'password_confirmation', 'token'),
                function (User $user, string $password) use ($request) {
                    try {
                        $user->forceFill([
                            'password' => Hash::make($password),
                        ])->setRememberToken(Str::random(60));
                        $user->getConnection()->transaction(function () use ($user) {
                            $user->save();
                            $user->tokens()->delete();
                            if (config('session.driver') === 'database') {
                                DB::connection(config('session.connection'))->table(config('session.table'))
                                    ->where('user_id', $user->id)->delete();
                            }
                        });
                        if ($request->hasSession() && $request->user()?->is($user)) {
                            Auth::guard('web')->logout();
                            $request->session()->invalidate();
                            $request->session()->regenerateToken();
                        }
                        event(new PasswordReset($user));
                    } catch (\Throwable $unexpectedError) {
                        BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                }
            );

            if ($status !== Password::PASSWORD_RESET) {
                throw ValidationException::withMessages(['email' => [__($status)]]);
            }

            return response()->json(['status' => __($status)]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
