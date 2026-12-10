<?php

// Ye Inbox ki chat list, chat shuru karna, assignment, status, typing aur read receipts handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\ConversationAssignmentService;
use App\Services\InboundMediaMirror;
use App\Services\MetaCloudApiService;
use App\Services\RealtimeBroadcaster;
use App\Support\AccountContext;
use App\Support\InboxResponseCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

use function Illuminate\Support\defer;

class ConversationController extends Controller
{
    // Inbox actions ke dependencies leta hai.
    public function __construct(
        private RealtimeBroadcaster $realtime,
        private ConversationAssignmentService $assignments,
        private MetaCloudApiService $meta,
    ) {}

    // Inbox ke liye visible conversations fetch karta hai.
    public function index(Request $request): JsonResponse
    {
        try {
            $perPage = min(max($request->integer('per_page', 50), 1), 100);
            $filters = $request->validate([
                'search' => ['sometimes', 'nullable', 'string', 'max:255'],
                'status' => ['sometimes', 'in:all,waiting,unassigned,expiring,unread,open,pending,closed,templates'],
                'pagination' => ['sometimes', 'in:cursor'],
                'cursor' => ['sometimes', 'nullable', 'string', 'max:512'],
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

            $cursorPagination = ($filters['pagination'] ?? null) === 'cursor';
            $query = Conversation::query();
            if ($cursorPagination) {
                $query->select([
                    'id', 'owner_id', 'contact_id', 'assigned_agent_id', 'status', 'inbox_kind', 'unread_count',
                    'last_message_text', 'last_message_at', 'last_inbound_at', 'last_reply_at', 'created_at',
                    'updated_at', 'ai_autoreply_disabled', 'ai_reply_count', 'ai_handoff_summary',
                ])->with('contact:id,owner_id,name,phone,phone_normalized,wa_user_id,wa_username,avatar_url,created_at');
            }
            $query->with(['contact.tags', 'assignedAgent:id,name,avatar_url'])->withCount('notes');
            $status = $filters['status'] ?? 'all';
            abort_if($status === 'templates' && ! $request->user()->isOwner(), 403);
            $query->inboxKind($status === 'templates');

            if (! $request->user()->canViewWorkspaceInbox()) {
                $query->where('assigned_agent_id', $request->user()->id);
            }

            $search = trim($request->string('search')->toString());
            if ($search !== '') {
                $query->whereHas('contact', function ($q) use ($search) {
                    $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                    $digits = \App\Support\Phone::hasNumberFormat($search) ? \App\Support\Phone::normalize($search) : null;
                    $q->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("wa_username LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("wa_user_id LIKE ? ESCAPE '!'", [$pattern]);
                    if ($digits) {
                        $q->orWhere('phone_normalized', 'like', '%'.$digits.'%');
                    }
                });
            }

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
            } elseif (! in_array($status, ['all', 'templates'], true)) {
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

            if ($cursorPagination) {
                if ($waitingFirst) {
                    $query->orderBy('last_inbound_at')->orderByDesc('updated_at');
                } elseif ($status === 'templates') {
                    $query->orderByDesc('last_message_at');
                } else {
                    $query->selectRaw("COALESCE(last_message_at, '1970-01-01 00:00:00') AS inbox_cursor_time")
                        ->orderByDesc('inbox_cursor_time');
                }
                $total = $status === 'unread' && ! $request->filled('cursor') ? (clone $query)->count() : null;
                $page = $query->orderByDesc('id')->cursorPaginate(min($perPage, 30));

                return response()->json($total === null ? $page : $page->toArray() + ['total' => $total]);
            }

            $query = $waitingFirst
                ? $query->orderBy('last_inbound_at')->orderByDesc('updated_at')
                : $query->orderByDesc('last_message_at')->orderByDesc('updated_at');
            $query->orderByDesc('id');

            $ownerId = AccountContext::currentOwnerId();
            if ($ownerId === null || app()->runningUnitTests() || ! $request->user()->isOwner()
                || ! empty($search) || $status !== 'all' || $assigned !== 'all'
                || $perPage !== 30 || $request->integer('page', 1) !== 1) {
                return response()->json($query->paginate($perPage));
            }

            $payload = InboxResponseCache::remember($ownerId, 'owner-normal-list', fn () => $query->paginate($perPage)->toArray());

            return response()->json($payload);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected conversation ki details deta hai.
    public function show(Conversation $conversation): JsonResponse
    {
        try {
            return response()->json($conversation->load(['contact.tags', 'assignedAgent:id,name,avatar_url'])->loadCount('notes'));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected conversation delete karta hai.
    public function destroy(Conversation $conversation, InboundMediaMirror $mediaMirror): JsonResponse
    {
        try {
            $recipients = $this->realtime->recipients($conversation);
            $mediaMessageIds = DB::transaction(function () use ($conversation) {
                $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
                $mediaMessageIds = $conversation->messages()
                    ->where(fn ($query) => $query->whereNotNull('media_url')->orWhereNotNull('media_type'))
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

    // Inbox ka unread count fetch karta hai.
    public function unreadCount(Request $request): JsonResponse
    {
        try {
            $query = Conversation::query()->inboxKind()->where('unread_count', '>', 0);
            if (! $request->user()->canViewWorkspaceInbox()) {
                $query->where('assigned_agent_id', $request->user()->id);
            }

            return response()->json(['count' => $query->count()]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Chat ka typing event bhejta hai.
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

    // Chat ko read mark karta hai.
    public function markRead(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $throughId = $request->validate(['through_message_id' => ['sometimes', 'integer', 'min:1']])['through_message_id'] ?? null;
            $user = $request->user();
            [$message, $unread, $changed] = DB::transaction(function () use ($conversation, $throughId, $user) {
                $locked = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
                abort_unless($user->isOwner() || (int) $locked->assigned_agent_id === (int) $user->id, 404);
                $incoming = Message::query()->where('conversation_id', $locked->id)->where('sender_type', 'customer');
                if ($throughId) {
                    abort_unless((clone $incoming)->whereKey($throughId)->exists(), 404);
                }
                $message = (clone $incoming)->whereNotNull('message_id')
                    ->when($throughId, fn ($query) => $query->where('id', '<=', $throughId))
                    ->latest('id')->first();
                $unread = $throughId && $locked->unread_count
                    ? min((int) $locked->unread_count, $incoming->where('id', '>', $throughId)->count())
                    : 0;
                $changed = (int) $locked->unread_count !== $unread;
                if ($changed) {
                    $locked->update(['unread_count' => $unread]);
                }

                return [$message, $unread, $changed];
            });
            if ($changed) {
                $this->realtime->conversationUpdated($conversation->fresh());
            }

            // Local read state is always cleared immediately; the Meta receipt is
            // attempted after the response is flushed so a provider outage never
            // blocks the inbox for the agent.
            if ($message) {
                defer(fn () => $this->syncCustomerReadReceipt($conversation, $message));
            }

            return response()->json(['ok' => true, 'unread_count' => $unread]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Incoming message ki read receipt Meta ko bhejta hai.
    /**
     * Send the customer-side blue-tick receipt for the latest inbound message.
     *
     * Meta only needs the most recent inbound wamid; sending it also marks all
     * earlier messages as read. We store local and provider state in the
     * message meta so repeated opens never produce duplicate requests.
     */
    private function syncCustomerReadReceipt(Conversation $conversation, Message $message): void
    {
        try {
            $meta = is_array($message->meta) ? $message->meta : [];
            if (! empty($meta['read_receipt_sent_at'])) {
                return;
            }
            $readAt = $meta['read_at'] ?? now()->toIso8601String();

            $phoneNumberId = (string) ($meta['phone_number_id'] ?? '');
            $config = WhatsappConfig::query()
                ->where('owner_id', $conversation->owner_id)
                ->when($phoneNumberId !== '', fn ($query) => $query->where('phone_number_id', $phoneNumberId))
                ->latest('id')
                ->first();

            if (! $config || $config->status !== 'connected' || ! $config->access_token || ! $config->phone_number_id) {
                if (empty($meta['read_at'])) {
                    $message->forceFill(['meta' => $meta + ['read_at' => $readAt]])->save();
                }

                return;
            }

            $lock = Cache::store('file')->lock(
                'whatsapp:read-receipt:'.$conversation->owner_id.':'.$message->message_id,
                10,
            );

            if (! $lock->get()) {
                return;
            }

            try {
                $fresh = Message::query()->where('owner_id', $conversation->owner_id)->whereKey($message->id)->first();
                if (! $fresh || ! empty($fresh->meta['read_receipt_sent_at'])) {
                    return;
                }
                $sent = $this->meta->markMessageRead($config, (string) $message->message_id);

                $freshMeta = is_array($fresh->meta) ? $fresh->meta : [];
                $freshMeta['read_at'] ??= $readAt;
                if ($sent) {
                    $freshMeta['read_receipt_sent_at'] = now()->toIso8601String();
                    unset($freshMeta['read_receipt_error']);
                } else {
                    $freshMeta['read_receipt_attempted_at'] = now()->toIso8601String();
                    $freshMeta['read_receipt_error'] = 'Meta did not confirm the read receipt.';
                }
                $fresh->forceFill(['meta' => $freshMeta])->save();
            } finally {
                $lock->release();
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            Log::warning('whatsapp.read_receipt.sync_failed', [
                'conversation_id' => $conversation->id,
                'owner_id' => $conversation->owner_id,
                'exception_type' => $unexpectedError::class,
            ]);
        }
    }

    // Contact ke saath chat shuru karta hai.
    public function start(Request $request): JsonResponse
    {
        try {
            $data = $request->validate(['contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')->where('owner_id', AccountContext::currentOwnerId())]]);

            $user = $request->user();
            $conversation = Conversation::firstOrCreate(
                ['contact_id' => $data['contact_id']],
                [
                    'owner_id' => AccountContext::currentOwnerId(),
                    'status' => 'open',
                    'assigned_agent_id' => $user->isOwner() ? null : $user->id,
                ],
            );

            abort_if(! $user->isOwner() && ($conversation->isTemplateOnly()
                || ($conversation->assigned_agent_id && (int) $conversation->assigned_agent_id !== (int) $user->id)), 404);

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

    // Assignment ke liye workspace agents fetch karta hai.
    public function agents(Request $request): JsonResponse
    {
        try {
            $ownerId = AccountContext::currentOwnerId();
            $query = User::query()->orderBy('name')
                ->inWorkspace($ownerId);
            if ($request->boolean('assignment_picker')) {
                abort_unless($request->user()->isOwner(), 403);
                return response()->json($query->with('assignedRole')->get(['id', 'name', 'is_active', 'role_id', 'owner_id'])->map(fn (User $member) => [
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

    // Conversation kisi agent ko assign karta hai.
    public function assign(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $data = $request->validate([
                'assignee_id' => ['nullable', 'integer', 'min:1'],
            ]);
            $assigneeId = empty($data['assignee_id']) ? null : (int) $data['assignee_id'];

            $result = $this->assignments->assign($conversation, $assigneeId, $request->user());

            return response()->json($result['conversation']->load(['contact', 'assignedAgent']));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Conversation ka status update karta hai.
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
