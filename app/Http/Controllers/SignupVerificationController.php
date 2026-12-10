<?php

// Ye signup ke baad email verification aur resend flow handle karta hai.

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SignupVerificationController extends Controller
{
    // Signup email verify karne ka notice dikhata hai.
    public function notice(Request $request)
    {
        return $request->user()->requiresSignupVerification()
            ? Inertia::render('SignupVerificationPage', ['email' => $request->user()->email])
            : redirect('/');
    }

    // Signed link se signup email verify karta hai.
    public function verify(Request $request, string $id, string $hash)
    {
        $user = User::query()->whereNotNull('signup_terms_accepted_at')->where('is_active', true)->findOrFail($id);
        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);
        abort_if($request->user() && $request->user()->isNot($user), 403);

        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        return redirect($request->user() ? route('whatsapp.onboarding') : '/login');
    }

    // Signup verification email dobara bhejta hai.
    public function resend(Request $request)
    {
        if ($request->user()->requiresSignupVerification()) {
            try {
                $request->user()->sendEmailVerificationNotification();
            } catch (\Throwable $exception) {
                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                abort(503, 'Verification email could not be sent. Try again shortly.');
            }
        }

        return response()->noContent();
    }
}
