<?php

// Ye reconnect ya fallback sync ke waqt Inbox ko naye ya updated chats aur messages deta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\RealtimePayload;
use App\Support\AccountContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RealtimeSyncController extends Controller
{
    // Inbox sync service leta hai.
    public function __construct(private RealtimePayload $payload) {}

    // Reconnect ke baad updated chats aur messages fetch karta hai.
    public function index(Request $request): JsonResponse
    {
        try {
            foreach (['skip_messages', 'skip_conversations'] as $flag) {
                $value = $request->input($flag);
                if ($value === 'true' || $value === 'false') {
                    $request->merge([$flag => $value === 'true']);
                }
            }
            $data = $request->validate([
                'conversation_id' => ['sometimes', 'integer', Rule::exists('conversations', 'id')->where('owner_id', AccountContext::currentOwnerId())],
                'after_id' => ['sometimes', 'integer', 'min:0'],
                'since' => ['sometimes', 'date'],
                'message_since' => ['sometimes', 'date'],
                'through' => ['sometimes', 'date'],
                'oldest_id' => ['sometimes', 'integer', 'min:0'],
                'message_cursor' => ['sometimes', 'integer', 'min:0'],
                'conversation_cursor' => ['sometimes', 'integer', 'min:0'],
                'skip_messages' => ['sometimes', 'boolean'],
                'skip_conversations' => ['sometimes', 'boolean'],
                'inbox_kind' => ['sometimes', 'in:normal,templates'],
            ]);
            $owner = $request->user()->isOwner();
            $templates = ($data['inbox_kind'] ?? 'normal') === 'templates';
            abort_if($templates && ! $owner, 403);

            $serverTime = isset($data['through']) ? Carbon::parse($data['through']) : now();
            // Include the boundary second because the database timestamps have second precision.
            $since = isset($data['since']) ? Carbon::parse($data['since'])->startOfSecond() : null;
            $messageSince = isset($data['message_since']) ? Carbon::parse($data['message_since'])->startOfSecond() : $since;
            $workspaceInbox = $request->user()->canViewWorkspaceInbox();
            $userId = $request->user()->id;

            $messages = collect();
            $conversationAccessible = null;
            if (! empty($data['conversation_id']) && empty($data['skip_messages'])) {
                $conversationAccessible = Conversation::query()->whereKey($data['conversation_id'])
                    ->when(! $owner, fn ($query) => $query->inboxKind())
                    ->when(! $workspaceInbox, fn ($query) => $query->where('assigned_agent_id', $userId))->exists();
            }
            if ($conversationAccessible) {
                $messages = Message::query()
                    ->where('conversation_id', $data['conversation_id'])
                    ->when(! $owner, fn ($query) => $query->whereHas('conversation', fn ($conversation) => $conversation->inboxKind()
                        ->when(! $workspaceInbox, fn ($query) => $query->where('assigned_agent_id', $userId))))
                    ->where('id', '>', $data['message_cursor'] ?? 0)
                    ->where('updated_at', '<=', $serverTime)
                    ->where(function ($query) use ($data, $messageSince) {
                        try {
                            if (! $messageSince || ! empty($data['after_id'])) {
                                $query->where('id', '>', $data['after_id'] ?? 0);
                            }
                            if ($messageSince) {
                                $query->orWhere(fn ($changed) => $changed->where('updated_at', '>=', $messageSince)
                                    ->where('id', '>=', $data['oldest_id'] ?? 0));
                            }
                        } catch (\Throwable $unexpectedError) {
                            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                            throw $unexpectedError;
                        }
                    })
                    ->with([
                        'replyTo:id,content_text,sender_type,content_type,filename',
                        'template:id,owner_id,name,language,body_text',
                        'reactions:id,message_id,actor_type,actor_id,emoji,created_at',
                    ])
                    ->orderBy('id')
                    ->limit(101)
                    ->get();
            }

            $conversations = collect();
            if (empty($data['skip_conversations'])) {
                $conversations = Conversation::query()
                    ->where(function ($query) use ($templates, $since): void {
                        $query->inboxKind($templates);
                        if ($templates && $since) {
                            $query->orWhere('inbox_promoted_at', '>=', $since);
                        }
                    })
                    ->when(! $workspaceInbox, fn ($query) => $query->where('assigned_agent_id', $userId))
                    ->with(['contact.tags', 'assignedAgent:id,name,avatar_url'])
                    ->withCount('notes')
                    ->when($since, fn ($query) => $query->where('updated_at', '>=', $since))
                    ->when($since, fn ($query) => $query->orderBy('id'), fn ($query) => $query->orderByDesc('updated_at'))
                    ->where('id', '>', $data['conversation_cursor'] ?? 0)
                    ->where('updated_at', '<=', $serverTime)
                    ->limit(101)
                    ->get();
            }

            return response()->json([
                'conversation_accessible' => $conversationAccessible,
                'messages' => $messages->take(100)->map(fn (Message $message) => $this->payload->message($message)),
                'conversations' => $conversations->take(100)->map(fn (Conversation $conversation) => $this->payload->conversation($conversation)),
                'next_message_cursor' => $messages->count() > 100 ? $messages[99]->id : null,
                'next_conversation_cursor' => $since && $conversations->count() > 100 ? $conversations[99]->id : null,
                'server_time' => $serverTime->toISOString(),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
