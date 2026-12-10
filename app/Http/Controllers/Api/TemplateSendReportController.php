<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Organization;
use App\Services\InboundMediaMirror;
use App\Support\AccountContext;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class TemplateSendReportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->isOwner(), 403);

        return $this->report($request, (int) AccountContext::currentOwnerId())->header('Cache-Control', 'private, no-store');
    }

    public function organization(Request $request, Organization $organization): JsonResponse
    {
        return $this->report($request, (int) $organization->owner_user_id);
    }

    public function conversations(Request $request, Organization $organization): JsonResponse
    {
        $filters = $request->validate(['kind' => 'nullable|in:normal,templates', 'search' => 'nullable|string|max:100']);
        return AccountContext::runFor((int) $organization->owner_user_id, function () use ($filters): JsonResponse {
            $query = Conversation::query()
                ->inboxKind(($filters['kind'] ?? '') === 'templates')
                ->with('contact:id,owner_id,name,phone')
                ->select('id', 'owner_id', 'contact_id', 'last_message_at', 'status');
            $search = trim($filters['search'] ?? '');
            if ($search !== '') {
                $query->whereHas('contact', fn ($contact) => $this->matchContact($contact, $search));
            }

            return response()->json($query->orderByDesc('id')->cursorPaginate(30));
        });
    }

    public function history(Organization $organization, int $conversation): JsonResponse
    {
        $ownerId = (int) $organization->owner_user_id;
        Conversation::forOwner($ownerId)->findOrFail($conversation, ['id']);

        return response()->json(DB::table('messages')->where('owner_id', $ownerId)->where('conversation_id', $conversation)
            ->select('id', 'sender_type', 'content_type', 'content_text', 'template_name', 'filename', 'media_type',
                'status', 'created_at', 'provider_timestamp', 'error_code', 'error_title', 'error_details')
            ->selectRaw("CASE WHEN media_url IS NOT NULL AND media_url <> '' THEN 1 ELSE 0 END as has_media")
            ->orderByDesc('id')->cursorPaginate(30));
    }

    public function media(Organization $organization, int $conversation, int $message, MessageController $messages, InboundMediaMirror $mirror)
    {
        return AccountContext::runFor((int) $organization->owner_user_id, function () use ($conversation, $message, $messages, $mirror) {
            Conversation::query()->findOrFail($conversation, ['id']);
            $attachment = Message::query()->where('conversation_id', $conversation)->findOrFail($message);

            return $messages->media($attachment, $mirror);
        });
    }

    private function report(Request $request, int $ownerId): JsonResponse
    {
        abort_unless($ownerId > 0, 404);
        $filters = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'search' => 'nullable|string|max:100',
            'template' => 'nullable|string|max:150',
            'status' => 'nullable|in:queued,pending,processing,sent,delivered,read,failed,cancelled',
            'source' => 'nullable|in:enquiry,broadcast,automation,manual,api,unknown',
            'sender' => 'nullable|integer|min:1',
            'enquiry_type' => 'nullable|string|max:100',
        ]);

        // Pick a single matching log or broadcast recipient to keep one row per message.
        $enquiry = DB::table('enquiry_api_logs as log')->select('log.id')
            ->whereColumn('log.message_id', 'm.id')->whereColumn('log.owner_id', 'm.owner_id')->orderByDesc('log.id')->limit(1);
        $broadcast = DB::table('broadcast_recipients as recipient')->select('recipient.broadcast_id')
            ->whereColumn('recipient.message_id', 'm.id')->whereColumn('recipient.owner_id', 'm.owner_id')->orderByDesc('recipient.id')->limit(1);
        $grammar = DB::connection()->getQueryGrammar();
        $automation = $grammar->wrap('m.meta->automation_session_id');
        $origin = $grammar->wrap('m.meta->source');
        $broadcastId = $grammar->wrap('m.meta->broadcast_id');
        $source = "CASE WHEN e.source = 'enquiry' OR {$origin} = 'api_enquiry' THEN 'enquiry'
            WHEN b.id IS NOT NULL OR {$origin} = 'broadcast' OR e.source = 'broadcast' THEN 'broadcast'
            WHEN {$automation} IS NOT NULL THEN 'automation' WHEN e.id IS NOT NULL OR {$origin} = 'public_api' THEN 'api'
            WHEN u.id IS NOT NULL THEN 'manual' ELSE 'unknown' END";

        $query = DB::table('messages as m')
            ->join('conversations as v', fn ($join) => $join->on('v.id', '=', 'm.conversation_id')->on('v.owner_id', '=', 'm.owner_id'))
            ->join('contacts as c', fn ($join) => $join->on('c.id', '=', 'v.contact_id')->on('c.owner_id', '=', 'm.owner_id'))
            ->leftJoin('message_templates as t', fn ($join) => $join->on('t.id', '=', 'm.message_template_id')->on('t.owner_id', '=', 'm.owner_id'))
            ->leftJoin('users as u', fn ($join) => $join->on('u.id', '=', 'm.sender_id')
                ->where(fn ($scope) => $scope->whereColumn('u.id', 'm.owner_id')->orWhereColumn('u.owner_id', 'm.owner_id')))
            ->leftJoin('enquiry_api_logs as e', fn ($join) => $join->on('e.id', '=', DB::raw('('.$enquiry->toSql().')')))
            ->leftJoin('broadcasts as b', fn ($join) => $join->on('b.id', '=', DB::raw('('.$broadcast->toSql().')'))->on('b.owner_id', '=', 'm.owner_id'))
            ->where('m.owner_id', $ownerId)->where('m.content_type', 'template')->where('m.sender_type', '<>', 'customer')
            ->select('m.id', 'm.conversation_id', 'm.created_at', 'm.provider_timestamp', 'm.status', 'm.template_name',
                'm.error_code', 'm.error_title', 'm.error_details', 'c.name as recipient_name', 'c.phone',
                't.language', 't.category', 'u.name as sender_name', 'u.id as sender_id',
                'e.api_key_id', 'e.enquiry_type')
            ->selectRaw("{$source} as source, {$automation} as automation_session_id, COALESCE(b.id, {$broadcastId}) as broadcast_id")
            ->selectRaw("EXISTS (SELECT 1 FROM messages AS reply WHERE reply.conversation_id = m.conversation_id
                AND reply.owner_id = m.owner_id AND reply.sender_type = 'customer' AND reply.id > m.id) as later_inbound");
        foreach (['template' => 'm.template_name', 'sender' => 'u.id', 'status' => 'm.status', 'enquiry_type' => 'e.enquiry_type'] as $key => $column) {
            if (isset($filters[$key])) {
                $query->where($column, $filters[$key]);
            }
        }
        if (isset($filters['source'])) {
            $query->whereRaw("({$source}) = ?", [$filters['source']]);
        }
        if (isset($filters['from'])) {
            $query->where('m.created_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }
        if (isset($filters['to'])) {
            $query->where('m.created_at', '<', Carbon::parse($filters['to'])->addDay()->startOfDay());
        }
        if (($search = trim($filters['search'] ?? '')) !== '') {
            $query->where(fn ($contact) => $this->matchContact($contact, $search, 'c.'));
        }

        return response()->json($query->orderByDesc('m.id')->cursorPaginate(30));
    }

    private function matchContact($query, string $search, string $prefix = ''): void
    {
        $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $query->whereRaw("{$prefix}name LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereRaw("{$prefix}phone LIKE ? ESCAPE '!'", [$pattern]);
        if (Phone::hasNumberFormat($search) && ($digits = Phone::normalize($search))) {
            $query->orWhere($prefix.'phone_normalized', 'like', '%'.$digits.'%');
        }
    }
}
