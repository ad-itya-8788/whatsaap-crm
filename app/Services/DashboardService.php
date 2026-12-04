<?php

// Ye file Dashboard metrics, activity aur chart data ke liye hai.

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
        SUM(CASE WHEN sender_type IN ('agent', 'bot') THEN 1 ELSE 0 END) as outbound,
        SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed";

    public function overview(int $days = 7): array
    {
        try {
            [$from, $to, $previousFrom, $previousTo] = $this->range($days);
            $target = $this->replyTargetMinutes();
            $attention = $this->attentionSummary($target);
            $volume = $this->volumeRows($from, $to);
            $previousVolume = Message::query()
                ->whereBetween('created_at', [$previousFrom, $previousTo])
                ->selectRaw(self::MESSAGE_COUNTS)
                ->first();
            $conversationStatuses = Conversation::query()
                ->selectRaw("SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) as open,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                    SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) as closed")
                ->first();

            $previousConversations = Conversation::query()
                ->whereBetween('created_at', [$previousFrom, $previousTo])
                ->count();

            return [
                'days' => $days,
                'generated_at' => now()->toIso8601String(),
                'kpis' => [
                    'newConversations' => array_sum(array_column($volume, 'newConversations')),
                    'newConversationsPrevious' => $previousConversations,
                    'messagesSentPrevious' => (int) $previousVolume->outbound,
                    'messagesReceivedPrevious' => (int) $previousVolume->inbound,
                    'failedMessagesPrevious' => (int) $previousVolume->failed,
                ],
                'conversationStatuses' => [
                    'open' => (int) $conversationStatuses->open,
                    'pending' => (int) $conversationStatuses->pending,
                    'closed' => (int) $conversationStatuses->closed,
                ],
                'volume' => ['series' => $volume],
                'attention' => $attention,
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function attentionSummary(int $target): array
    {
        try {
            $now = now();
            $waitingQuery = Conversation::query()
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
                });

            $waiting = (clone $waitingQuery)
                ->selectRaw('COUNT(*) as total,
                    MIN(last_inbound_at) as oldest_waiting_at,
                    SUM(CASE WHEN last_inbound_at <= ? THEN 1 ELSE 0 END) as over_target,
                    SUM(CASE WHEN last_inbound_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as windows_closing',
                    [$now->copy()->subMinutes($target), $now->copy()->subDay(), $now->copy()->subHours(22)])
                ->first();
            $unassigned = Conversation::query()
                ->where('status', 'open')
                ->whereNull('assigned_agent_id')
                ->count();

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
                'windowsClosing' => (int) $waiting->windows_closing,
                'failed' => $failed,
                'failedMessages' => $failedMessages,
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function activity(int $limit = 5): array
    {
        try {
            $limit = min(max($limit, 1), 5);

            return Message::query()
                ->with(['conversation:id,contact_id', 'conversation.contact:id,name,phone'])
                ->latest()
                ->orderByDesc('id')
                ->limit($limit)
                ->get(['id', 'conversation_id', 'sender_type', 'status', 'content_text', 'template_name', 'media_type', 'provider_timestamp', 'created_at', 'error_code', 'error_title'])
                ->map(function (Message $message) {
                    try {
                        $contact = $message->conversation?->contact;
                        $errorCode = $message->error_code !== null ? (int) $message->error_code : null;
                        $errorTitle = $message->error_title !== null ? (string) $message->error_title : null;

                        return [
                            'id' => $message->id,
                            'type' => $message->sender_type,
                            'status' => $message->status,
                            'title' => $contact?->name ?: $contact?->phone ?: 'Unknown contact',
                            'preview' => $message->content_text ?: $message->template_name ?: $message->media_type,
                            'conversationId' => $message->conversation_id,
                            'timestamp' => ($message->provider_timestamp ?: $message->created_at)?->toIso8601String(),
                            'errorCode' => $errorCode,
                            'errorTitle' => $errorTitle,
                            'failureReason' => $this->friendlyProviderError($errorCode, $errorTitle),
                        ];
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                })
                ->all();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function friendlyProviderError(?int $code, ?string $title): ?string
    {
        try {
            return match ($code) {
                132001 => 'Template unavailable for the selected WhatsApp account.',
                131037 => 'WhatsApp display name approval required.',
                default => null,
            };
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
            $conversations = Conversation::query()
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
                ->groupByRaw('DATE(created_at)')
                ->pluck('total', 'day');

            $messages = $this->messageVolumeBy($from, $to, 'DATE(created_at)');

            $series = [];
            for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
                $key = $day->toDateString();
                $row = $messages->get($key);

                $series[] = [
                    'date' => $key,
                    'newConversations' => (int) ($conversations->get($key) ?? 0),
                    'inbound' => (int) ($row->inbound ?? 0),
                    'outbound' => (int) ($row->outbound ?? 0),
                    'failed' => (int) ($row->failed ?? 0),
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
            $to = now()->endOfDay();
            $from = now()->subDays(max($days, 1) - 1)->startOfDay();
            $previousTo = $from->copy()->subSecond();
            $previousFrom = $from->copy()->subDays(max($days, 1))->startOfDay();

            return [$from, $to, $previousFrom, $previousTo];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
