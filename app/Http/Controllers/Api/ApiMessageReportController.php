<?php

// Ye API se bheje gaye messages ki reports, filters aur CSV export handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EnquiryApiLog;
use App\Support\CsvExport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApiMessageReportController extends Controller
{
    private const COLUMNS = [
        'id', 'recipient_name', 'phone', 'enquiry_id', 'enquiry_type', 'template_name', 'application_name',
        'api_key_id', 'source', 'status', 'created_at', 'status_at', 'message_id', 'whatsapp_message_id',
        'error_code', 'error_reason', 'request_method', 'request_endpoint', 'http_status', 'duration_ms',
    ];

    // API message report ki filtered list deta hai.
    public function index(Request $request): JsonResponse
    {
        try {
            $query = $this->filtered($request);
            $counts = (clone $query)->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
            $summary = [
                'total' => $counts->sum(),
                'successful' => $counts->only(['sent', 'delivered', 'read'])->sum(),
                'delivered' => $counts->only(['delivered', 'read'])->sum(),
                'read' => (int) ($counts['read'] ?? 0),
                'failed' => (int) ($counts['failed'] ?? 0),
                'pending' => $counts->only(['pending', 'sending', 'accepted'])->sum(),
                'completed' => $counts->get('completed', 0),
            ];

            return response()->json([
                'report' => $query->orderByDesc('created_at')->orderByDesc('id')->paginate(25, self::COLUMNS),
                'summary' => $summary,
            ])->header('Cache-Control', 'private, no-store');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API message report ke filter options deta hai.
    public function options(): JsonResponse
    {
        try {
            $options = [];
            foreach (['application_name', 'enquiry_type', 'template_name'] as $column) {
                $options[$column] = EnquiryApiLog::query()->whereNotNull($column)->where($column, '!=', '')
                    ->distinct()->orderBy($column)->pluck($column);
            }

            return response()->json($options)->header('Cache-Control', 'private, no-store');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Filtered API message report CSV mein export karta hai.
    public function export(Request $request): StreamedResponse
    {
        try {
            $query = $this->filtered($request);

            return response()->streamDownload(function () use ($query): void {
                try {
                    $stream = fopen('php://output', 'w');
                    CsvExport::writeRow($stream, [
                        'ID', 'Parent or recipient', 'Phone', 'Enquiry type', 'Template', 'Application',
                        'API key reference', 'Source', 'Status', 'Requested at', 'Status updated at',
                        'WhatsApp message ID', 'Error code', 'Failure reason', 'Method', 'Endpoint', 'HTTP status', 'Duration (ms)',
                    ]);
                    foreach ($query->select(self::COLUMNS)->lazyByIdDesc(500) as $row) {
                        CsvExport::writeRow($stream, [
                            $row->id, $row->recipient_name, $row->phone, $row->enquiry_type, $row->template_name,
                            $row->application_name, $row->api_key_id, $row->source, $row->status === 'sending' ? 'pending' : $row->status,
                            $row->created_at?->toIso8601String(), $row->status_at?->toIso8601String(),
                            $row->whatsapp_message_id, $row->error_code, $row->error_reason,
                            $row->request_method, $row->request_endpoint, $row->http_status, $row->duration_ms,
                        ]);
                    }
                    fclose($stream);
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            }, 'api-message-reports.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Workspace aur filters ke hisaab se report query banata hai.
    private function filtered(Request $request): Builder
    {
        try {
            $filters = $request->validate([
                'period' => ['nullable', 'in:today,yesterday,last7,last30,month,custom,all'],
                'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
                'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
                'timezone' => ['nullable', 'timezone:all_with_bc'],
                'status' => ['nullable', 'in:successful,failed,pending,accepted,sent,delivered,read,completed'],
                'search' => ['nullable', 'string', 'max:100'],
                'application_name' => ['nullable', 'string', 'max:100'],
                'enquiry_type' => ['nullable', 'string', 'max:100'],
                'template_name' => ['nullable', 'string', 'max:255'],
                'page' => ['nullable', 'integer', 'min:1'],
                'records' => ['nullable', 'in:tests,messages'],
            ]);
            $query = EnquiryApiLog::query();
            $query->where('source', ($filters['records'] ?? '') === 'tests' ? '=' : '!=', 'integration_test');
            $tz = $filters['timezone'] ?? config('app.timezone');
            $today = CarbonImmutable::today($tz);
            [$start, $end] = match ($filters['period'] ?? 'all') {
                'today' => [$today, $today->addDay()],
                'yesterday' => [$today->subDay(), $today],
                'last7' => [$today->subDays(6), $today->addDay()],
                'last30' => [$today->subDays(29), $today->addDay()],
                'month' => [$today->startOfMonth(), $today->addDay()],
                'custom' => [CarbonImmutable::parse($filters['from'], $tz), CarbonImmutable::parse($filters['to'], $tz)->addDay()],
                default => [null, null],
            };
            if ($start) {
                $query->where('created_at', '>=', $start->setTimezone(config('app.timezone')))
                    ->where('created_at', '<', $end->setTimezone(config('app.timezone')));
            }
            if (! empty($filters['status'])) {
                $query->whereIn('status', match ($filters['status']) {
                    'successful' => ['sent', 'delivered', 'read'],
                    'pending' => ['pending', 'sending', 'accepted'],
                    'delivered' => ['delivered', 'read'],
                    default => [$filters['status']],
                });
            }
            foreach (['application_name', 'enquiry_type', 'template_name'] as $column) {
                if (isset($filters[$column])) {
                    $query->where($column, $filters[$column]);
                }
            }
            if (isset($filters['search'])) {
                $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']).'%';
                $digits = preg_replace('/\D/', '', $filters['search']);
                $query->where(function (Builder $search) use ($term, $digits): void {
                    try {
                        $search->whereRaw("recipient_name like ? escape '!'", [$term])->orWhereRaw("phone like ? escape '!'", [$term]);
                        if ($digits !== '') {
                            $search->orWhere('phone', 'like', '%'.$digits.'%');
                        }
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });
            }

            return $query;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
