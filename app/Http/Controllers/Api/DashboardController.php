<?php

// Ye Dashboard ke overview numbers, recent activity, campaign stats aur hourly message volume deta hai.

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
    public function __construct(private readonly DashboardService $dashboard)
    {
    }

    public function overview(Request $request): JsonResponse
    {
        try {
            $data = $this->dashboard->overview($this->days($request));
            $user = $request->user();
            $data['queue'] = $this->visibleThreads($user, $data['queue']);
            $data['attention']['queue'] = $data['queue'];
            $data['attention']['failedMessages'] = $this->visibleThreads($user, $data['attention']['failedMessages']);

            return response()->json($data);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function activity(Request $request): JsonResponse
    {
        try {
            $limit = min(max($request->integer('limit', 5), 1), 5);

            return response()->json($this->visibleThreads($request->user(), $this->dashboard->activity($limit)));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function campaigns(Request $request): JsonResponse
    {
        try {
            $data = $this->dashboard->campaigns($this->days($request));
            $data['failures'] = $this->visibleThreads($request->user(), $data['failures']);

            return response()->json($data);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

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
