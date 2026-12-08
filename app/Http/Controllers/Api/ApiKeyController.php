<?php

// Ye workspace ki API keys ki list, nayi key banana, access update karna aur key revoke karna handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApiKeyController extends Controller
{
    // Workspace ki API keys fetch karta hai.
    public function index(): JsonResponse
    {
        try {
            return response()->json(['data' => ApiKey::query()->latest('id')->get(), 'scopes' => ApiKey::SCOPES]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Nayi API key banata hai.
    public function store(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:100'],
                'scopes' => ['present', 'array', 'max:'.count(ApiKey::SCOPES)],
                'scopes.*' => ['required', 'string', 'distinct', Rule::in(ApiKey::SCOPES)],
                'expires_at' => ['nullable', 'date', 'after:now'],
            ]);
            $token = 'wacrm_live_'.bin2hex(random_bytes(32));
            $key = ApiKey::create($data + [
                'created_by' => $request->user()->id,
                'key_prefix' => substr($token, 0, 23),
                'key_hash' => hash('sha256', $token),
            ]);

            return response()->json(['data' => $key, 'token' => $token], 201)->header('Cache-Control', 'no-store');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API key ki details aur access update karta hai.
    public function update(Request $request, ApiKey $apiKey): JsonResponse
    {
        try {
            $data = $request->validate([
                'name' => ['sometimes', 'required', 'string', 'max:100'],
                'scopes' => ['sometimes', 'present', 'array', 'max:'.count(ApiKey::SCOPES)],
                'scopes.*' => ['required', 'string', 'distinct', Rule::in(ApiKey::SCOPES)],
                'is_active' => ['sometimes', 'boolean'],
                'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            ]);

            $apiKey->update($data);

            return response()->json(['data' => $apiKey->refresh()]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected API key revoke karta hai.
    public function destroy(ApiKey $apiKey): JsonResponse
    {
        try {
            ApiKey::query()->whereKey($apiKey->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

            return response()->json(['data' => $apiKey->refresh()]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
