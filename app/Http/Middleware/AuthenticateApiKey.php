<?php

// Ye file API key, workspace aur scopes verify karna ke liye hai.

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Models\User;
use App\Support\AccountContext;
use App\Support\AdminEnquiryApplication;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiKey
{
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        try {
            $token = $request->bearerToken() ?? '';
            $application = $request->attributes->get(AdminEnquiryApplication::class);
            $key = null;
            if ($application instanceof AdminEnquiryApplication && $scope === 'enquiries:send'
                && in_array($request->method().' '.$request->path(), ['GET api/v1/enquiry-types', 'POST api/v1/enquiries'], true)) {
                $key = ApiKey::forOwner($application->ownerId)->find($application->keyId);
            } elseif (preg_match('/\Awacrm_live_[a-f0-9]{64}\z/', $token)) {
                $key = ApiKey::withoutGlobalScope('account')->where('key_hash', hash('sha256', $token))->first();
            }

            if (! $key || ! $key->isUsable()) {
                return response()->json(['error' => ['code' => 'unauthorized', 'message' => 'A valid API key is required.']], 401);
            }

            $owner = $key->owner_id ? User::query()->find($key->owner_id) : null;
            if (! $owner?->is_active || ! $owner->isOwner() || $owner->requiresSignupVerification()) {
                return response()->json(['error' => ['code' => 'unauthorized', 'message' => 'The account for this API key is inactive.']], 401);
            }

            // Sirf key introspection bina scope chalti hai. Baaki routes ko valid scope chahiye.
            $introspection = $scope === null && $request->routeIs('public-api.me');
            $knownScope = in_array($scope, ApiKey::SCOPES, true);
            $grantedScopes = is_array($key->scopes) ? $key->scopes : [];
            if (! $introspection && (! $knownScope || ! in_array($scope, $grantedScopes, true))) {
                $message = $knownScope
                    ? "This API key is missing the '$scope' scope."
                    : 'This API operation has no valid permission configured.';

                return response()->json(['error' => ['code' => 'forbidden', 'message' => $message]], 403);
            }

            $expectedOwner = $request->attributes->get('crm.internal_public_api');
            abort_if($expectedOwner !== null && $expectedOwner !== (int) $owner->id, 403);
            $expectedKey = $request->attributes->get('crm.integration_test_key_id');
            abort_if($expectedKey !== null && $expectedKey !== (int) $key->id, 403);

            AccountContext::setOwnerId((int) $owner->id, $request);

            if (! $request->attributes->get('crm.internal_public_api')) {
                $limitKey = 'crm-api:'.$key->id;
                $limit = max(1, (int) config('services.api_key.rate_limit_per_minute', 120));
                if (RateLimiter::tooManyAttempts($limitKey, $limit)) {
                    return response()->json(['error' => ['code' => 'rate_limited', 'message' => 'This key exceeded its request limit.']], 429)
                        ->header('Retry-After', (string) RateLimiter::availableIn($limitKey));
                }
                RateLimiter::hit($limitKey, 60);
            }

            if (! $key->last_used_at || $key->last_used_at->lt(now()->subMinute())) {
                $key->forceFill(['last_used_at' => now()])->save();
            }
            $request->attributes->set(ApiKey::class, $key);

            $response = AccountContext::runFor((int) $owner->id, fn () => $next($request));
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
