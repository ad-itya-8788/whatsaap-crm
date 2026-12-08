<?php

// Ye Settings ke enquiry test form ko existing API se connect karta hai. Yahan enquiry types load aur test enquiry submit hoti hai.

namespace App\Http\Controllers;

use App\Services\EnquiryMessagingService;
use App\Support\AccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class EnquiryTestProxyController extends Controller
{
    // Test form ke liye configured enquiry types fetch karta hai.
    public function types(Request $request, Router $router): Response
    {
        try {
            $query = $request->query('include') === 'fields' ? ['include' => 'fields'] : [];

            return $this->forward($request, $router, '/api/v1/enquiry-types', $query);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Settings form se test enquiry submit karta hai.
    public function submit(Request $request, Router $router): Response
    {
        try {
            $rules = EnquiryMessagingService::rules();
            $payload = $request->validate([
                'consent' => ['accepted'],
                'name' => $rules['name'],
                'phone' => [...$rules['phone'], 'regex:/\A(?:\+[1-9]|00[1-9])/'],
                'enquiry_type' => $rules['enquiry_type'],
                'enquiry_id' => $rules['enquiry_id'],
                'branch' => $rules['branch'],
                'course' => $rules['course'],
                'variables' => $rules['variables'],
                'variables.*' => $rules['variables.*'],
            ]);
            unset($payload['consent']);

            $fingerprint = 'school-enquiry:'.AccountContext::currentOwnerId().':'.hash_hmac('sha256', $payload['enquiry_id'], config('app.key'));
            if (! Cache::add($fingerprint, true, now()->addMinute())) {
                return response()->json(['error' => [
                    'code' => 'duplicate_enquiry',
                    'message' => 'This enquiry is already being processed. Please wait for the confirmation before submitting again.',
                ]], 409)->header('Cache-Control', 'private, no-store');
            }

            $response = $this->forward($request, $router, '/api/v1/enquiries', $payload);
            if (! $response->isSuccessful()) {
                Cache::forget($fingerprint);
            }
            if ($response instanceof JsonResponse && $response->isSuccessful()) {
                $body = $response->getData(true);
                unset($body['data']['contact_id'], $body['data']['conversation_id'], $body['data']['template_name']);
                $response->setData($body);
            }

            return $response;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Test request ko existing Enquiry API par forward karta hai.
    private function forward(Request $outer, Router $router, string $path, array $payload = []): Response
    {
        try {
            $key = config('services.enquiry_test.api_key');
            if (! is_string($key) || trim($key) === '') {
                return response()->json(['error' => ['message' => 'Online enquiries are temporarily unavailable. Please contact the school.']], 503)
                    ->header('Cache-Control', 'private, no-store');
            }

            // Dispatch the public route through its middleware without a loopback HTTP connection.
            $request = Request::create($path, $outer->method(), $payload, [], [], [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.trim($key),
                'REMOTE_ADDR' => $outer->ip(),
            ]);
            $request->attributes->set('crm.internal_public_api', AccountContext::currentOwnerId());
            $originalRoute = $outer->route();
            app()->instance('request', $request);
            try {
                $response = (clone $router)->dispatch($request);
                $response->headers->set('Cache-Control', 'private, no-store');

                return $response;
            } finally {
                app()->instance('request', $outer);
                app()->instance(\Illuminate\Routing\Route::class, $originalRoute);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
