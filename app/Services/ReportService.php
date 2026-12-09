<?php

// Ye file conversation, delivery aur agent activity reports ke liye hai.

namespace App\Services;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class ReportService
{
    private const OUTBOUND_SENDERS = ['agent', 'bot'];

    private const REPORTABLE_STATUSES = ['sent', 'delivered', 'read', 'failed'];

    public function overview(Carbon $from, Carbon $to, ?User $user, bool $includeDetails = true): array
    {
        try {
            [$previousFrom, $previousTo] = $this->previousRange($from, $to);

            $current = $this->summary($from, $to, $user);
            $previous = $this->summary($previousFrom, $previousTo, $user);

            return [
                'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
                'comparisons' => [
                    'conversations' => $this->comparison($current['conversations'], $previous['conversations']),
                    'messages' => $this->comparison($current['messages'], $previous['messages']),
                    'inbound' => $this->comparison($current['inbound'], $previous['inbound']),
                    'outbound' => $this->comparison($current['outbound'], $previous['outbound']),
                ],
                'delivery' => [
                    'rate' => $current['delivery_rate'],
                    'failure_rate' => $current['failure_rate'],
                    'eligible' => $current['eligible'],
                    'delivered' => $current['delivered'],
                    'read' => $current['read'],
                    'failed' => $current['failed'],
                ],
                'statuses' => $this->statuses($current),
                'trend' => $this->trend($from, $to, $user),
                ...($includeDetails ? [
                    'agents' => $this->agents($from, $to, $user),
                    'activity' => $this->activity($from, $to, $user),
                ] : []),
            ] + $current;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function agents(Carbon $from, Carbon $to, ?User $user): array
    {
        try {
            $assigned = $this->conversationQuery($user)
                ->whereBetween('created_at', [$from, $to])
                ->whereNotNull('assigned_agent_id')
                ->selectRaw("assigned_agent_id as user_id,
                    COUNT(*) as assigned,
                    COALESCE(SUM(CASE WHEN status IN ('open', 'pending') THEN 1 ELSE 0 END), 0) as active_conversations,
                    COALESCE(SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END), 0) as closed")
                ->groupBy('assigned_agent_id')
                ->get()
                ->keyBy('user_id');

            $replies = $this->messageQuery($user)
                ->whereBetween('created_at', [$from, $to])
                ->where('sender_type', 'agent')
                ->whereNotNull('sender_id')
                ->selectRaw('sender_id as user_id, COUNT(*) as replies')
                ->groupBy('sender_id')
                ->get()
                ->keyBy('user_id');

            $ownerId = AccountContext::currentOwnerId();

            return User::query()
                ->where('is_active', true)
                ->inWorkspace($ownerId)
                ->when($user && ! $user->isOwner(), fn (Builder $query) => $query->whereKey($user->id))
                ->orderBy('name')
                ->get(['id', 'name', 'avatar_url'])
                ->map(function (User $agent) use ($assigned, $replies) {
                    try {
                        $row = $assigned->get($agent->id);
                        $replyRow = $replies->get($agent->id);

                        return [
                            'user_id' => $agent->id,
                            'name' => $agent->name,
                            'avatar_url' => $agent->avatar_url,
                            'assigned' => (int) ($row->assigned ?? 0),
                            'active_conversations' => (int) ($row->active_conversations ?? 0),
                            'closed' => (int) ($row->closed ?? 0),
                            'replies' => (int) ($replyRow->replies ?? 0),
                        ];
                    } catch (\Throwable $unexpectedError) {
                        BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                })
                ->all();
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function trend(Carbon $from, Carbon $to, ?User $user): array
    {
        try {
            $conversations = $this->conversationQuery($user)
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
                ->groupByRaw('DATE(created_at)')
                ->pluck('total', 'day');

            $messages = $this->messageQuery($user)
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw("DATE(created_at) as day,
                    COUNT(*) as total,
                    COALESCE(SUM(CASE WHEN sender_type IN ('agent', 'bot') AND status = 'failed' THEN 1 ELSE 0 END), 0) as failed")
                ->groupByRaw('DATE(created_at)')
                ->get()
                ->keyBy('day');

            $trend = [];
            for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
                $key = $day->toDateString();
                $messageRow = $messages->get($key);

                $trend[] = [
                    'date' => $key,
                    'conversations' => (int) ($conversations->get($key) ?? 0),
                    'messages' => (int) ($messageRow->total ?? 0),
                    'failed' => (int) ($messageRow->failed ?? 0),
                ];
            }

            return $trend;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function activity(Carbon $from, Carbon $to, ?User $user): array
    {
        try {
            return $this->messageQuery($user)
                ->with(['conversation:id,contact_id', 'conversation.contact:id,name,phone'])
                ->whereBetween('created_at', [$from, $to])
                ->whereIn('status', self::REPORTABLE_STATUSES)
                ->whereIn('sender_type', self::OUTBOUND_SENDERS)
                ->latest()
                ->orderByDesc('id')
                ->limit(5)
                ->get(['id', 'conversation_id', 'status', 'template_name', 'created_at'])
                ->map(function (Message $message) {
                    try {
                        $contact = $message->conversation?->contact;

                        return [
                            'id' => $message->id,
                            'status' => $message->status,
                            'recipient' => $contact?->name ?: $contact?->phone ?: 'Unknown recipient',
                            'template_name' => $message->template_name,
                            'at' => $message->created_at?->toIso8601String(),
                        ];
                    } catch (\Throwable $unexpectedError) {
                        BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                })
                ->all();
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function summary(Carbon $from, Carbon $to, ?User $user): array
    {
        try {
            $conversations = $this->conversationQuery($user)
                ->whereBetween('created_at', [$from, $to])
                ->count();

            $row = $this->messageQuery($user)
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw("COUNT(*) as total,
                    COALESCE(SUM(CASE WHEN sender_type = 'customer' THEN 1 ELSE 0 END), 0) as inbound,
                    COALESCE(SUM(CASE WHEN sender_type IN ('agent', 'bot') THEN 1 ELSE 0 END), 0) as outbound,
                    COALESCE(SUM(CASE WHEN sender_type IN ('agent', 'bot') AND status IN ('sent', 'delivered', 'read', 'failed') THEN 1 ELSE 0 END), 0) as eligible,
                    COALESCE(SUM(CASE WHEN sender_type IN ('agent', 'bot') AND status = 'sent' THEN 1 ELSE 0 END), 0) as sent,
                    COALESCE(SUM(CASE WHEN sender_type IN ('agent', 'bot') AND status = 'delivered' THEN 1 ELSE 0 END), 0) as delivered,
                    COALESCE(SUM(CASE WHEN sender_type IN ('agent', 'bot') AND status = 'read' THEN 1 ELSE 0 END), 0) as read_count,
                    COALESCE(SUM(CASE WHEN sender_type IN ('agent', 'bot') AND status = 'failed' THEN 1 ELSE 0 END), 0) as failed,
                    COALESCE(SUM(CASE WHEN sender_type IN ('agent', 'bot') AND status IN ('pending', 'sending') THEN 1 ELSE 0 END), 0) as pending")
                ->first();

            $outbound = (int) $row->outbound;
            $eligible = (int) $row->eligible;
            $failed = (int) $row->failed;

            return [
                'conversations' => (int) $conversations,
                'messages' => (int) $row->total,
                'inbound' => (int) $row->inbound,
                'outbound' => $outbound,
                'sent' => (int) $row->sent,
                'delivered' => (int) $row->delivered,
                'read' => (int) $row->read_count,
                'failed' => $failed,
                'pending' => (int) $row->pending,
                'eligible' => $eligible,
                'delivery_rate' => $eligible > 0
                    ? round(((int) $row->delivered + (int) $row->read_count) / $eligible * 100, 1)
                    : null,
                'failure_rate' => $eligible > 0 ? round($failed / $eligible * 100, 1) : null,
            ];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function statuses(array $summary): array
    {
        try {
            $counts = [
                'sent' => (int) ($summary['sent'] ?? 0),
                'delivered' => (int) ($summary['delivered'] ?? 0),
                'read' => (int) ($summary['read'] ?? 0),
                'failed' => (int) ($summary['failed'] ?? 0),
                'pending' => (int) ($summary['pending'] ?? 0),
            ];
            $total = array_sum($counts);

            return collect($counts)->map(function (int $count) use ($total) {
                try {
                    return [
                        'count' => $count,
                        'percent' => $total > 0 ? round($count / $total * 100, 1) : 0,
                    ];
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            })->all();
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function comparison(int $current, int $previous): array
    {
        try {
            if ($previous <= 0) {
                return ['current' => $current, 'previous' => $previous, 'percent' => null, 'direction' => null];
            }

            $percent = round(($current - $previous) / $previous * 100, 1);

            return [
                'current' => $current,
                'previous' => $previous,
                'percent' => $percent,
                'direction' => $percent > 0 ? 'up' : ($percent < 0 ? 'down' : 'flat'),
            ];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function previousRange(Carbon $from, Carbon $to): array
    {
        try {
            $days = $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
            $previousTo = $from->copy()->subDay()->endOfDay();
            $previousFrom = $previousTo->copy()->subDays($days - 1)->startOfDay();

            return [$previousFrom, $previousTo];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function conversationQuery(?User $user): Builder
    {
        try {
            $query = Conversation::query();

            if ($user && ! $user->isOwner()) {
                $query->where('assigned_agent_id', $user->id);
            }

            return $query;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function messageQuery(?User $user): Builder
    {
        try {
            $query = Message::query();

            if ($user && ! $user->isOwner()) {
                $query->whereIn(
                    'conversation_id',
                    Conversation::query()->where('assigned_agent_id', $user->id)->select('id'),
                );
            }

            return $query;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
