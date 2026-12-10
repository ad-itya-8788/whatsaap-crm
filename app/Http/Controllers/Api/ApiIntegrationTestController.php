<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\EnquiryApiLog;
use App\Services\EnquiryMessagingService;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ApiIntegrationTestController extends Controller
{
    private const ENDPOINTS = [
        'me' => ['GET', '/api/v1/me'],
        'mappings' => ['GET', '/api/v1/template-mappings'],
        'types' => ['GET', '/api/v1/enquiry-types'],
        'enquiry' => ['POST', '/api/v1/enquiries'],
        'templates' => ['GET', '/api/v1/templates'],
        'status' => ['GET', '/api/v1/message-status'],
    ];

    // Selected application ki key validate karke asli public API route chalata hai.
    public function __invoke(Request $request, ApiKey $apiKey, Router $router, ExceptionHandler $exceptions): Response
    {
        $input = $request->validate([
            'endpoint' => ['required', Rule::in(array_keys(self::ENDPOINTS))],
            'payload' => ['sometimes', 'array'],
            'confirm_send' => ['accepted_if:endpoint,enquiry'],
        ]);
        [$method, $path] = self::ENDPOINTS[$input['endpoint']];
        $payload = $input['payload'] ?? [];
        $token = (string) $request->header('X-Integration-Key', '');
        $start = hrtime(true);
        $requestId = (string) Str::uuid();

        if (! preg_match('/\Awacrm_live_[a-f0-9]{64}\z/', $token)
            || ! hash_equals($apiKey->key_hash, hash('sha256', $token))) {
            $response = response()->json(['error' => [
                'code' => 'unauthorized',
                'message' => 'Enter the original API key for the selected application.',
            ]], 401);
        } else {
            $inner = Request::create($path, $method, $method === 'GET' ? $payload : [], [], [], [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/json',
                'REMOTE_ADDR' => $request->ip(),
            ], $method === 'POST' ? json_encode($payload, JSON_THROW_ON_ERROR) : null);
            $inner->attributes->set('crm.integration_test_key_id', (int) $apiKey->id);

            app()->instance('request', $inner);
            try {
                $response = (clone $router)->dispatch($inner);
            } catch (ValidationException|HttpExceptionInterface $error) {
                $response = $exceptions->render($inner, $error);
            } catch (Throwable $error) {
                $exceptions->report($error);
                $response = response()->json(['error' => [
                    'code' => 'temporary_unavailable',
                    'message' => 'The API could not confirm the request.',
                ]], 500);
            } finally {
                app()->instance('request', $request);
                app()->instance(Route::class, $request->route());
            }
        }

        if (! str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            $response = response()->json(['error' => [
                'code' => 'invalid_api_response',
                'message' => 'The API returned an unexpected response.',
            ]], 502);
        }

        $duration = (int) round((hrtime(true) - $start) / 1_000_000);
        if (! in_array($response->getStatusCode(), [401, 403], true)) {
            $this->record($apiKey, $requestId, $method, $path, $payload, $response, $duration);
        }
        $response->headers->set('X-Request-ID', $requestId);
        $response->headers->set('X-Execution-Time-Ms', (string) $duration);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    // Test audit ko existing API log mein save karta hai, secret ya request body ke bina.
    private function record(ApiKey $key, string $requestId, string $method, string $path, array $payload, Response $response, int $duration): void
    {
        $body = json_decode((string) $response->getContent(), true);
        $status = $response->getStatusCode();
        $digits = $method === 'POST' && is_string($payload['phone'] ?? null) && strlen($payload['phone']) <= 50
            ? EnquiryMessagingService::phoneDigits($payload['phone'])
            : null;
        try {
            $mapping = $method === 'POST' && is_string($payload['enquiry_type'] ?? null)
                && strlen($payload['enquiry_type']) <= 100
                ? $key->mappings()->where('enquiry_type', $payload['enquiry_type'])->first(['enquiry_type', 'template_name'])
                : null;
            EnquiryApiLog::create([
                'owner_id' => AccountContext::currentOwnerId(),
                'api_key_id' => $key->id,
                'application_name' => $key->name,
                'enquiry_id' => 'test:'.$requestId,
                'source' => 'integration_test',
                'enquiry_type' => $mapping?->enquiry_type ?? '',
                'phone' => $digits === null ? '' : '+'.$digits,
                'template_name' => $mapping?->template_name,
                'status' => $response->isSuccessful() ? 'completed' : 'failed',
                'status_at' => now(),
                'http_status' => $status,
                'duration_ms' => $duration,
                'request_method' => $method,
                'request_endpoint' => $path,
                'whatsapp_message_id' => $method === 'POST' ? data_get($body, 'data.whatsapp_message_id') : null,
                'error_code' => $response->isSuccessful() ? null : Str::limit((string) (data_get($body, 'error.code') ?? 'http_'.$status), 64, ''),
                'error_reason' => $response->isSuccessful() ? null : Str::limit((string) (data_get($body, 'error.message') ?? 'The API test returned HTTP '.$status.'.'), 500, ''),
            ]);
        } catch (Throwable $error) {
            // Audit failure se confirmed send ka response nahi badalta.
            BackendExceptionLog::write($error, __METHOD__);
        }
    }
}
