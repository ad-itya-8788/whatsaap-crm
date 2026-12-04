<?php

// Ye file owner jaise required roles check karna ke liye hai.

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = $request->user();
            if (! $user || ! $user->isOwner()) {
                abort(403, 'Forbidden');
            }

            return $next($request);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
