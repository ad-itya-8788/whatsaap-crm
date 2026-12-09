<?php

// Ye selected date range ke conversation, delivery aur agent performance reports deta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReportService;
use App\Models\Organization;
use App\Services\SuperAdmin\OrganizationReportDocuments;
use App\Support\AccountContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    // Reports service leta hai.
    public function __construct(private readonly ReportService $reports)
    {
    }

    // Reports page ke summary metrics deta hai.
    public function overview(Request $request, OrganizationReportDocuments $documents): JsonResponse|StreamedResponse
    {
        try {
            [$from, $to] = $this->range($request);

            $format = $request->validate(['format' => 'sometimes|in:xlsx,pdf'])['format'] ?? null;
            $user = $request->user();

            if ($format === null) {
                return response()->json($this->reports->overview($from, $to, $user));
            }

            $ownerId = AccountContext::currentOwnerId();
            abort_unless($ownerId, 403);
            $name = Organization::query()->where('owner_user_id', $ownerId)->value('name') ?? 'WhatsApp workspace';
            $report = $this->reports->overview($from, $to, $user, includeDetails: false);

            return $documents->workspaceDownload($report, $name,
                $user->isOwner() ? 'Organization overview' : 'Assigned conversations overview', $format);

        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Agent performance ka report deta hai.
    public function agents(Request $request): JsonResponse
    {
        try {
            [$from, $to] = $this->range($request);

            return response()->json($this->reports->agents($from, $to, $request->user()));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected date range ki reporting trend deta hai.
    public function trend(Request $request): JsonResponse
    {
        try {
            [$from, $to] = $this->range($request);

            return response()->json($this->reports->trend($from, $to, $request->user()));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Report ki date range validate karta hai.
    private function range(Request $request): array
    {
        try {
            $request->merge([
                'from' => $request->input('from', now()->subDays(29)->toDateString()),
                'to' => $request->input('to', now()->toDateString()),
            ]);

            $validated = $request->validate([
                'from' => ['date_format:Y-m-d'],
                'to' => ['date_format:Y-m-d', 'after_or_equal:from'],
            ]);

            $from = Carbon::parse($validated['from'])->startOfDay();
            $to = Carbon::parse($validated['to'])->endOfDay();

            if ($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) > 364) {
                throw ValidationException::withMessages([
                    'to' => ['Choose a date range of 365 days or less.'],
                ]);
            }

            return [$from, $to];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
