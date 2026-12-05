<?php

// Ye file CRM module permissions check karna ke liye hai.

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsureModuleAccess
{
    public function handle(Request $request, Closure $next, string ...$modules): Response
    {
        try {
            $user = $request->user();
            abort_unless($user, 401);

            foreach ($modules as $module) {
                [$key, $action] = array_pad(explode('.', $module, 2), 2, 'view');
                if ($user->hasPermission($key, $action)) {
                    return $next($request);
                }
            }

            abort_if($request->is('api/*'), 403);

            return Inertia::render('AccessDeniedPage')->toResponse($request)->setStatusCode(403);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
