<?php

// Ye file Dashboard metrics aur chart data ke liye hai.

namespace App\Services;

use App\Models\Conversation;
use App\Models\Message;
use App\Support\AccountContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    private const MESSAGE_COUNTS = "SUM(CASE WHEN sender_type = 'customer' THEN 1 ELSE 0 END) as inbound,
        SUM(CASE WHEN sender_type IN ('agent', 'bot') THEN 1 ELSE 0 END) as outbound";

    public function overview(int $days = 7): array
    {
        try {
            [$from, $to] = $this->range($days);
            $conversationStatuses = Conversation::query()
                ->selectRaw("SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) as open,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                    SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) as closed,
                    SUM(CASE WHEN status = 'open' AND assigned_agent_id IS NULL THEN 1 ELSE 0 END) as unassigned")
                ->first();

            return [
                'days' => $days,
                'generated_at' => now()->toIso8601String(),
                'conversationStatuses' => [
                    'open' => (int) $conversationStatuses->open,
                    'pending' => (int) $conversationStatuses->pending,
                    'closed' => (int) $conversationStatuses->closed,
                ],
                'volume' => ['series' => $this->volumeRows($from, $to)],
                'attention' => $this->attentionSummary($this->replyTargetMinutes(), (int) $conversationStatuses->unassigned),
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function attentionSummary(int $target, int $unassigned): array
    {
        try {
            $now = now();
            $waiting = Conversation::query()
                ->whereIn('status', ['open', 'pending'])
                ->whereNotNull('last_inbound_at')
                ->where(function ($inner) {
                    try {
                        $inner->whereNull('last_reply_at')
                                ->orWhereColumn('last_reply_at', '<', 'last_inbound_at');
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                })
                ->selectRaw('COUNT(*) as total,
                    MIN(last_inbound_at) as oldest_waiting_at,
                    SUM(CASE WHEN last_inbound_at <= ? THEN 1 ELSE 0 END) as over_target',
                    [$now->copy()->subMinutes($target)])
                ->first();

            $failedQuery = Message::query()
                ->where('status', 'failed')
                ->where('created_at', '>=', $now->copy()->subDay());
            $failed = (clone $failedQuery)->count();
            $failedMessages = (clone $failedQuery)
                ->with(['conversation:id,contact_id', 'conversation.contact:id,name,phone'])
                ->latest()
                ->limit(10)
                ->get(['id', 'conversation_id', 'content_text', 'template_name', 'error_code', 'error_title', 'created_at'])
                ->map(function (Message $message) {
                    try {
                        $contact = $message->conversation?->contact;

                        return [
                            'id' => $message->id,
                            'conversationId' => $message->conversation_id,
                            'contactName' => $contact?->name,
                            'contactPhone' => $contact?->phone,
                            'preview' => $message->content_text ?: $message->template_name,
                            'errorCode' => $message->error_code !== null ? (int) $message->error_code : null,
                            'errorTitle' => $message->error_title,
                            'at' => $message->created_at?->toIso8601String(),
                        ];
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                })
                ->all();

            return [
                'waiting' => (int) $waiting->total,
                'oldestWaitingSince' => $waiting->oldest_waiting_at === null ? null : Carbon::parse($waiting->oldest_waiting_at)->toIso8601String(),
                'waitingOverTarget' => (int) $waiting->over_target,
                'unassigned' => $unassigned,
                'failed' => $failed,
                'failedMessages' => $failedMessages,
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function hourlyVolume(int $days = 7): array
    {
        try {
            [$from, $to] = $this->range($days);
            $messages = $this->messageVolumeBy($from, $to, 'SUBSTR(created_at, 12, 2)');
            $hours = [];
            for ($hour = 0; $hour < 24; $hour++) {
                $row = $messages->get(sprintf('%02d', $hour));
                $hours[] = [
                    'hour' => $hour,
                    'inbound' => (int) ($row->inbound ?? 0),
                    'outbound' => (int) ($row->outbound ?? 0),
                ];
            }

            return $hours;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function volumeRows(Carbon $from, Carbon $to): array
    {
        try {
            $messages = $this->messageVolumeBy($from, $to, 'DATE(created_at)');

            $series = [];
            for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
                $key = $day->toDateString();
                $row = $messages->get($key);

                $series[] = [
                    'date' => $key,
                    'inbound' => (int) ($row->inbound ?? 0),
                    'outbound' => (int) ($row->outbound ?? 0),
                ];
            }

            return $series;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function messageVolumeBy(Carbon $from, Carbon $to, string $periodExpression): Collection
    {
        try {
            return Message::query()
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw("{$periodExpression} as period, ".self::MESSAGE_COUNTS)
                ->groupByRaw($periodExpression)
                ->get()
                ->keyBy('period');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function replyTargetMinutes(): int
    {
        try {
            $value = DB::table('crm_settings')->where('owner_id', AccountContext::currentOwnerId())->where('key', 'reply_target_minutes')->value('value');

            if (!is_string($value)) {
                return 15;
            }

            $decoded = json_decode($value, true);
            $minutes = is_int($decoded) || is_float($decoded) ? $decoded : (is_numeric($value) ? $value : 15);

            return max(1, min(1440, (int) $minutes));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function range(int $days): array
    {
        try {
            $now = now();

            return [$now->copy()->subDays(max($days, 1) - 1)->startOfDay(), $now->endOfDay()];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
