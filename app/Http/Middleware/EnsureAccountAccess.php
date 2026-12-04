<?php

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
            AccountContext::resolve($user);

            return $next($request);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
