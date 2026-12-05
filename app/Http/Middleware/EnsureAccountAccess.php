<?php

// Ye file signed-in user ka workspace aur session verify karna ke liye hai.

namespace App\Http\Middleware;

use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = $request->user();
            abort_unless($user, 401);
            $owner = AccountContext::resolve($user);
            if ($owner->requiresSignupVerification()) {
                abort_if($request->is('api/*') || $request->expectsJson(), 403, 'Verify your email to access your workspace.');

                return redirect()->route('verification.notice');
            }
            $expected = $request->header('X-CRM-Session');
            abort_if($expected !== null && $expected !== $user->id.':'.$owner->id, 401);

            $response = $next($request);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
