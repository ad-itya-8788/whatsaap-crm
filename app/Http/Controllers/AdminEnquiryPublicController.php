<?php

namespace App\Http\Controllers;

use App\Models\EnquiryApiLog;
use App\Models\TestEnquiry;
use App\Services\AdminEnquiryForm;
use App\Services\EnquiryMessagingService;
use App\Support\AccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class AdminEnquiryPublicController extends Controller
{
    public function __construct(private AdminEnquiryForm $forms) {}

    public function show(Request $request, int $owner, string $token): Response
    {
        $this->forms->publicSettings($owner, $token);
        $issued = time();

        return response()->view('admin-enquiry-form', [
            'endpoint' => $request->getBaseUrl().route('admin-enquiry.public', ['owner' => $owner, 'token' => $token], false),
            'proof' => $issued.'.'.$this->signature($request, $owner, $token, $issued),
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function types(Request $request, int $owner, string $token): JsonResponse
    {
        $settings = $this->forms->publicSettings($owner, $token);
        [$status, $body, $retry] = $this->forms->forward($request, $owner, $settings['key'], 'GET', ['include' => 'fields']);

        if ($status === 200) {
            $body['fields'] = (object) ($body['fields'] ?? []);
        }

        return $this->result($body, $status, $retry);
    }

    public function submit(Request $request, int $owner, string $token): JsonResponse
    {
        $settings = $this->forms->publicSettings($owner, $token);
        $this->validateProof($request, $owner, $token);
        $rules = EnquiryMessagingService::rules();
        $input = $request->validate(array_replace($rules, [
            'enquiry_id' => ['required', 'uuid'],
            'phone' => ['required', 'string', 'regex:/\A\+[1-9][0-9]{7,14}\z/'],
            'consent' => ['required', 'accepted'],
            'website' => ['prohibited'],
        ]));
        $reference = 'form-'.strtolower($input['enquiry_id']);

        return AccountContext::runFor($owner, function () use ($request, $owner, $settings, $input, $reference): JsonResponse {
            $existing = TestEnquiry::where('enquiry_id', $reference)->first();
            $mapping = $existing ? null : $this->forms->mappings($owner, $settings['key'], $input['enquiry_type'])->first();
            $fields = $existing?->form_data['fields'] ?? $mapping?->apiFields();
            if ($fields === null) {
                return $this->result(['error' => ['code' => 'mapping_not_found', 'message' => 'This enquiry type is unavailable.']], 422);
            }

            $payload = $this->payload($input, $reference, $fields);
            if ($existing) {
                return $this->replay($existing, $payload);
            }

            $limits = [
                'workspace:'.$owner => [60, 60],
                'phone:'.hash('sha256', $input['phone']) => [3, 3600],
                'ip:'.$owner.':'.$request->ip() => [8, 60],
            ];
            foreach ($limits as $key => [$maximum]) {
                $key = 'admin-enquiry:'.$key;
                if (RateLimiter::tooManyAttempts($key, $maximum)) {
                    return $this->result(['error' => ['code' => 'rate_limited', 'message' => 'Try again later.']],
                        429, (string) RateLimiter::availableIn($key));
                }
            }
            foreach ($limits as $key => [, $decay]) {
                RateLimiter::hit('admin-enquiry:'.$key, $decay);
            }

            $fingerprint = $payload;
            unset($fingerprint['enquiry_id']);
            $duplicate = 'admin-enquiry:duplicate:'.$owner.':'.hash_hmac('sha256', json_encode($fingerprint, JSON_THROW_ON_ERROR), config('app.key'));
            if (! Cache::add($duplicate, true, 120)) {
                $existing = TestEnquiry::where('enquiry_id', $reference)->first();
                return $existing ? $this->replay($existing, $payload) : $this->result([
                    'error' => ['code' => 'duplicate_enquiry', 'message' => 'This enquiry was recently submitted.'],
                ], 409);
            }

            $record = TestEnquiry::firstOrCreate(['enquiry_id' => $reference], [
                'api_key_id' => $settings['key'], 'name' => $payload['name'] ?? '', 'phone' => $payload['phone'],
                'email' => data_get($payload, 'variables.email'), 'enquiry_type' => $payload['enquiry_type'],
                'branch' => $payload['branch'] ?? null, 'course' => $payload['course'] ?? null,
                'form_data' => ['fields' => $fields, 'payload' => $payload], 'template_name' => $mapping->template->name,
                'template_language' => $mapping->template->language, 'status' => 'sending', 'consent_at' => now(),
            ]);
            if (! $record->wasRecentlyCreated) {
                return $this->replay($record, $payload);
            }

            [$http, $body, $retry] = $this->forms->forward($request, $owner, $settings['key'], 'POST', $payload);
            $log = $this->log($record);
            $status = $log?->status ?? data_get($body, 'data.status');
            if (! in_array($status, ['queued', 'processing', 'pending', 'accepted', 'sent', 'delivered', 'read', 'failed', 'cancelled'], true)) {
                $status = data_get($body, 'error.code') === 'pending' ? 'pending' : 'failed';
            }
            $record->update([
                'status' => $status, 'message_id' => $log?->message_id ?? data_get($body, 'data.message_id'),
                'template_name' => $log?->template_name ?? $record->template_name,
                'error_message' => $log?->error_reason ?? data_get($body, 'error.message'),
            ]);

            return $http >= 200 && $http < 300
                ? $this->replay($record, $payload)
                : $this->result(['error' => $body['error'] ?? ['code' => 'temporary_unavailable', 'message' => 'The send could not be confirmed.']], $http, $retry);
        });
    }

    private function payload(array $input, string $reference, array $fields): array
    {
        $payload = [
            'enquiry_id' => $reference, 'enquiry_type' => $input['enquiry_type'],
            'phone' => $input['phone'],
        ];
        if (filled($input['name'] ?? null)) {
            $payload['name'] = trim($input['name']);
        }
        $missing = [];
        sort($fields);
        foreach ($fields as $field) {
            $value = trim((string) data_get($input, $field, ''));
            if ($value === '' || ($field === 'variables.email' && (mb_strlen($value) > 255 || ! filter_var($value, FILTER_VALIDATE_EMAIL)))) {
                $missing[$field] = [$field === 'variables.email' ? 'Enter a valid email address.' : 'Complete this required field.'];
                continue;
            }
            data_set($payload, $field, $value);
        }
        if ($missing) {
            throw ValidationException::withMessages($missing);
        }

        return $payload;
    }

    private function replay(TestEnquiry $record, array $payload): JsonResponse
    {
        if ($record->form_data['payload'] != $payload) {
            return $this->result(['error' => ['code' => 'duplicate_enquiry', 'message' => 'This enquiry ID was already used.']], 409);
        }
        $log = $this->log($record);
        $status = $log?->status ?? $record->status;
        if ($status === 'failed') {
            return $this->result(['error' => ['code' => $log?->error_code ?: 'send_failed',
                'message' => $log?->error_reason ?? $record->error_message ?? 'WhatsApp could not send this message.']], 422);
        }

        return $this->result(['data' => [
            'enquiry_id' => $record->enquiry_id,
            'message_id' => $log?->message_id ?? $record->message_id,
            'status' => $status === 'sending' ? 'pending' : $status,
        ]], $status === 'queued' || $status === 'processing' ? 202 : 200);
    }

    private function log(TestEnquiry $record): ?EnquiryApiLog
    {
        return EnquiryApiLog::where('api_key_id', $record->api_key_id)
            ->where('source', 'enquiry')->where('enquiry_id', $record->enquiry_id)->first();
    }

    private function validateProof(Request $request, int $owner, string $token): void
    {
        [$time, $proof] = array_pad(explode('.', (string) $request->header('X-Enquiry-Form'), 2), 2, '');
        $issued = (int) $time;
        if (! ctype_digit($time) || $issued > time() - 2 || $issued < time() - 14_400
            || ! hash_equals($this->signature($request, $owner, $token, $issued), $proof)) {
            throw ValidationException::withMessages(['form' => ['Wait a moment before submitting, or reload the form if it has expired.']]);
        }
    }

    private function signature(Request $request, int $owner, string $token, int $issued): string
    {
        return hash_hmac('sha256', $request->session()->token().":{$owner}:{$token}:{$issued}", config('app.key'));
    }

    private function result(array $body, int $status, ?string $retry = null): JsonResponse
    {
        $response = response()->json($body, $status)->header('Cache-Control', 'private, no-store');
        if ($retry !== null) {
            $response->headers->set('Retry-After', $retry);
        }

        return $response;
    }
}
