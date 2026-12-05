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
            abort_unless(
                $user->is_active && $user->owner_id === null && $user->isSuperAdmin()
                    && $user->assignedRole->owner_id === null && $user->assignedRole->is_active,
                403,
                'Super Admin access required.',
            );

            $response = $next($request);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
