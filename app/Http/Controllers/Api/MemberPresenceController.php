<?php

// Ye team members ka online status dikhata hai aur unki recent activity update karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MemberPresenceController extends Controller
{
    // Team members ka presence data fetch karta hai.
    public function index(): JsonResponse
    {
        try {
            $ownerId = AccountContext::currentOwnerId();

            return response()->json(
                User::query()->where('is_active', true)->whereNotNull('last_seen_at')
                    ->inWorkspace($ownerId)
                    ->get(['id', 'presence_status', 'last_seen_at'])
                    ->keyBy('id')
            );
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Current member ki recent activity update karta hai.
    public function update(Request $request): Response
    {
        try {
            $data = $request->validate(['status' => ['required', 'in:online,away']]);
            User::query()->whereKey($request->user()->id)->toBase()->update([
                'presence_status' => $data['status'],
                'last_seen_at' => now(),
            ]);

            return response()->noContent();
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
