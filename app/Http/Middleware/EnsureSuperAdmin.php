<?php

// Ye middleware har Super Admin route ko platform administrator tak mehdoood rakhta hai.
// Sirf frontend link chhupana kaafi nahi, isliye direct URL/payload access bhi yahan block hota hai.

namespace App\Http\Middleware;

use App\Support\BackendExceptionLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = $request->user();

            abort_unless($user, 401);
            abort_unless($user->is_active && $user->isSuperAdmin(), 403, 'Super Admin access required.');

            return $next($request);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
