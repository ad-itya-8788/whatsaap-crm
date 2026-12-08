<?php

// Ye Dashboard ke overview numbers aur hourly message volume deta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\User;
use App\Services\DashboardService;
use App\Support\AccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    // Dashboard service leta hai.
    public function __construct(private readonly DashboardService $dashboard)
    {
    }

    // Dashboard ke summary numbers aur chats deta hai.
    public function overview(Request $request): JsonResponse
    {
        try {
            $data = $this->dashboard->overview($this->days($request));
            $user = $request->user();
            $data['attention']['failedMessages'] = $this->visibleThreads($user, $data['attention']['failedMessages']);

            return response()->json($data);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Hourly message volume fetch karta hai.
    public function hourlyVolume(Request $request): JsonResponse
    {
        try {
            $days = $this->days($request);
            $ownerId = AccountContext::currentOwnerId();
            $load = fn () => $this->dashboard->hourlyVolume($days);
            $volume = $ownerId
                ? Cache::store('file')->remember("workspace:{$ownerId}:dashboard:hourly:{$days}", 20, $load)
                : $load();

            return response()->json($volume);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // User ko accessible chats tak list filter karta hai.
    private function visibleThreads(User $user, array $rows): array
    {
        try {
            if ($user->isOwner()) {
                return $rows;
            }
            if (! $user->hasModuleAccess('inbox') || ! $rows) {
                return [];
            }
            $ids = Conversation::where('assigned_agent_id', $user->id)
                ->whereIn('id', array_column($rows, 'conversationId'))->pluck('id')->all();

            return array_values(array_filter($rows, fn ($row) => in_array($row['conversationId'], $ids, true)));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Dashboard date range ke days validate karta hai.
    private function days(Request $request): int
    {
        try {
            $validated = $request->validate([
                'days' => ['sometimes', 'integer', 'in:1,7,30,90'],
            ]);

            return (int) ($validated['days'] ?? 7);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
