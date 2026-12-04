<?php

// Ye file user account active hai ya nahi check karna ke liye hai.

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            if ($request->user()?->is_active) {
                return $next($request);
            }

            if ($request->hasSession() && Auth::guard('web')->check()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            if (! $request->is('api/*')) {
                return redirect()->route('login');
            }

            abort(401, 'This account has been deactivated.');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
