<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\User;
use App\Services\ConversationAssignmentService;
use App\Services\InboundMediaMirror;
use App\Services\RealtimeBroadcaster;
use App\Support\AccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ConversationController extends Controller
{
    public function __construct(
        private RealtimeBroadcaster $realtime,
        private ConversationAssignmentService $assignments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            $perPage = min(max($request->integer('per_page', 50), 1), 100);
            $filters = $request->validate([
                'search' => ['sometimes', 'nullable', 'string', 'max:255'],
                'status' => ['sometimes', 'in:all,waiting,unassigned,expiring,unread,open,pending,closed'],
                'assigned' => ['sometimes', 'string', function ($attribute, $value, $fail) {
                    try {
                        if (! in_array($value, ['all', 'me', 'unassigned'], true) && ! ctype_digit((string) $value)) {
                            $fail('The selected assigned filter is invalid.');
                        }
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                }],
            ]);

            $query = Conversation::query()
                ->with(['contact.tags', 'assignedAgent:id,name,avatar_url'])
                ->withCount('notes');

            if (! $request->user()->isOwner()) {
                $query->where('assigned_agent_id', $request->user()->id);
            }

            if ($search = $request->string('search')->toString()) {
                $query->whereHas('contact', function ($q) use ($search) {
                    try {
                        $q->where('name', 'like', "%{$search}%")
                                ->orWhere('phone', 'like', "%{$search}%")
                                ->orWhere('phone_normalized', 'like', "%{$search}%");
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });
            }

            $status = $filters['status'] ?? 'all';
            $waitingFirst = false;

            if ($status === 'unread') {
                $query->where('unread_count', '>', 0);
            } elseif ($status === 'waiting' || $status === 'expiring') {
                $query->whereIn('status', ['open', 'pending'])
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

                if ($status === 'expiring') {
                    $query->whereBetween('last_inbound_at', [now()->subDay(), now()->subHours(22)]);
                }

                $waitingFirst = true;
            } elseif ($status === 'unassigned') {
                $query->where('status', 'open')->whereNull('assigned_agent_id');
            } elseif ($status !== 'all') {
                $query->where('status', $status);
            }

            $assigned = $filters['assigned'] ?? 'all';
            if ($assigned === 'me') {
                $query->where('assigned_agent_id', $request->user()->id);
            } elseif ($assigned === 'unassigned') {
                $query->whereNull('assigned_agent_id');
            } elseif (ctype_digit((string) $assigned)) {
                $query->where('assigned_agent_id', (int) $assigned);
            }

            $query = $waitingFirst
                ? $query->orderBy('last_inbound_at')->orderByDesc('updated_at')
                : $query->orderByDesc('last_message_at')->orderByDesc('updated_at');

            return response()->json($query->orderByDesc('id')->paginate($perPage));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function show(Conversation $conversation): JsonResponse
    {
        try {
            return response()->json($conversation->load(['contact.tags', 'assignedAgent:id,name,avatar_url'])->loadCount('notes'));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function destroy(Conversation $conversation, InboundMediaMirror $mediaMirror): JsonResponse
    {
        try {
            $recipients = $this->realtime->recipients($conversation);
            $mediaMessageIds = DB::transaction(function () use ($conversation) {
                $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
                $mediaMessageIds = $conversation->messages()
                    ->where('sender_type', 'customer')
                    ->whereNotNull('media_url')
                    ->pluck('id')
                    ->all();

                $conversation->delete();

                return $mediaMessageIds;
            });

            foreach ($mediaMessageIds as $messageId) {
                $mediaMirror->deleteByMessageId($messageId);
            }

            $this->realtime->conversationDeleted((int) $conversation->id, $recipients);

            return response()->json(['ok' => true]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function unreadCount(Request $request): JsonResponse
    {
        try {
            $query = Conversation::query()->where('unread_count', '>', 0);
            if (! $request->user()->isOwner()) {
                $query->where('assigned_agent_id', $request->user()->id);
            }

            return response()->json(['count' => $query->count()]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function typing(Request $request, Conversation $conversation): \Illuminate\Http\Response
    {
        try {
            $user = $request->user();
            $this->realtime->conversationActivity($conversation, 'typing', 'user:'.$user->id, true, $user);

            return response()->noContent();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function markRead(Conversation $conversation): JsonResponse
    {
        try {
            $changed = Conversation::query()->whereKey($conversation->id)
                ->where('unread_count', '>', 0)->update(['unread_count' => 0]);
            if ($changed) {
                $this->realtime->conversationUpdated($conversation->fresh());
            }

            return response()->json(['ok' => true]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function start(Request $request): JsonResponse
    {
        try {
            $data = $request->validate(['contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')->where('owner_id', AccountContext::currentOwnerId())]]);

            $user = $request->user();
            $conversation = Conversation::firstOrCreate(
                ['contact_id' => $data['contact_id']],
                [
                    'owner_id' => AccountContext::currentOwnerId(),
                    'user_id' => $user->id,
                    'status' => 'open',
                    'assigned_agent_id' => $user->isOwner() ? null : $user->id,
                ],
            );

            if (! $conversation->wasRecentlyCreated && ! $conversation->assigned_agent_id && ! $user->isOwner()) {
                $this->assignments->assign($conversation, (int) $user->id, $user);
                $conversation = $conversation->fresh();
            }

            return response()->json($conversation->load('contact'));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function agents(Request $request): JsonResponse
    {
        try {
            $ownerId = AccountContext::currentOwnerId();
            $query = User::query()->orderBy('name')
                ->where(fn ($account) => $account->whereKey($ownerId)->orWhere('owner_id', $ownerId));
            if ($request->boolean('assignment_picker') && $request->user()->isOwner()) {
                return response()->json($query->with('assignedRole')->get(['id', 'name', 'is_active', 'role_id'])->map(fn (User $member) => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'unavailable_reason' => match (true) {
                        ! $member->is_active => 'Inactive',
                        ! $member->hasModuleAccess('inbox') => 'Needs Inbox access',
                        default => null,
                    },
                ]));
            }

            return response()->json($query->where('is_active', true)
                ->whereHas('assignedRole', fn ($role) => $role->where('slug', 'owner')->orWhereJsonContains('module_access', 'inbox'))
                ->get(['id', 'name']));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function assign(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $data = $request->validate([
                'assignee_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where(fn ($query) => $query->where('id', AccountContext::currentOwnerId())->orWhere('owner_id', AccountContext::currentOwnerId()))],
            ]);
            $assigneeId = empty($data['assignee_id']) ? null : (int) $data['assignee_id'];
            $this->authorizeAssignment($request->user(), $conversation, $assigneeId);

            $result = $this->assignments->assign($conversation, $assigneeId, $request->user());

            return response()->json($result['conversation']->load(['contact', 'assignedAgent']));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function authorizeAssignment(User $actor, Conversation $conversation, ?int $assigneeId): void
    {
        try {
            if ($actor->isOwner()) {
                return;
            }

            $current = $conversation->assigned_agent_id === null ? null : (int) $conversation->assigned_agent_id;
            if ($current === (int) $actor->id || ($current === null && $assigneeId === (int) $actor->id)) {
                return;
            }

            abort(404);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function updateStatus(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $data = $request->validate([
                'status' => ['required', 'in:open,pending,closed'],
            ]);

            $conversation->update([
                'status' => $data['status'],
                'closed_at' => $data['status'] === 'closed' ? now() : null,
            ]);
            $this->realtime->conversationUpdated($conversation->fresh());

            return response()->json($conversation->load(['contact', 'assignedAgent']));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
