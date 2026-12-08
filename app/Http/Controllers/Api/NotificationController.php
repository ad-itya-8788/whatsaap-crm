<?php

// Ye notification list, unread count, popup aur browser alerts, aur mark-as-read actions handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    // Current user ki notifications fetch karta hai.
    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json(
                Notification::query()
                    ->where('user_id', $request->user()->id)
                    ->latest()
                    ->paginate(min(max($request->integer('per_page', 50), 1), 100))
            );
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Unread notifications ka count deta hai.
    public function unreadCount(Request $request): JsonResponse
    {
        try {
            return response()->json([
                'count' => Notification::query()
                    ->where('user_id', $request->user()->id)
                    ->unread()
                    ->count(),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Popup ke liye recent notification events deta hai.
    public function popupEvents(Request $request): JsonResponse
    {
        try {
            $user = $request->user();
            $query = Notification::query()->where('user_id', $user->id);
            if (! $user->hasModuleAccess('notifications')) {
                $query->where('type', 'conversation_assigned');
            }

            $columns = ['id', 'type', 'title', 'body', 'data', 'created_at'];
            if ($request->has('after')) {
                $after = max(0, $request->integer('after'));
                $notifications = $query->where('id', '>', $after)->orderBy('id')->limit(20)->get($columns);
                $latestId = $notifications->last()?->id ?? $after;
                $hasMore = $notifications->count() === 20;
            } else {
                $latestId = 0;
                $notifications = $query->unread()
                    ->orderByDesc('id')->limit(4)->get($columns)->reverse()->values();
                $hasMore = false;
            }

            return response()->json([
                'latest_id' => $latestId,
                'has_more' => $hasMore,
                'events' => $notifications->map(fn (Notification $notification) => [
                    'id' => $notification->id,
                    'type' => $notification->type,
                    'title' => $notification->title,
                    'body' => $notification->body,
                    'data' => $notification->data,
                    'created_at' => $notification->created_at,
                ]),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected notification ko read mark karta hai.
    public function markRead(Request $request, Notification $notification): JsonResponse
    {
        try {
            if ($notification->user_id !== $request->user()->id) {
                abort(403);
            }

            $notification->update(['read_at' => now()]);

            return response()->json($notification);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Browser alerts ke liye visible incoming events deta hai.
    public function browserEvents(Request $request): JsonResponse
    {
        try {
            $user = $request->user();
            if (! $user->hasModuleAccess('inbox')) {
                return response()->json(['latest_id' => 0, 'events' => []]);
            }
            $query = Message::query()
                ->where('sender_type', 'customer')
                ->whereHas('conversation', function ($query) use ($user) {
                    try {
                        if ($user->isOwner()) {
                            return;
                        }

                        $query->where('assigned_agent_id', $user->id);
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });

            if (! $request->has('after')) {
                return response()->json(['latest_id' => (int) $query->max('id'), 'events' => []]);
            }

            $after = max(0, $request->integer('after'));
            $messages = $query->where('id', '>', $after)
                ->with('conversation.contact:id,name,wa_username,phone')
                ->orderBy('id')
                ->limit(20)
                ->get(['id', 'conversation_id', 'content_type', 'content_text', 'created_at']);

            return response()->json([
                'latest_id' => $messages->last()?->id ?: $after,
                'events' => $messages->map(fn (Message $message) => [
                    'id' => $message->id,
                    'conversation_id' => $message->conversation_id,
                    'contact_name' => $this->browserContactName($message),
                    'content_type' => $message->content_type,
                    'body' => $message->content_text,
                    'created_at' => $message->created_at,
                ]),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Browser alert ke liye contact ka display name deta hai.
    private function browserContactName(Message $message): string
    {
        try {
            $contact = $message->conversation?->contact;
            $name = trim((string) $contact?->name);
            $username = trim((string) $contact?->wa_username);

            return $name ?: ($username !== '' ? '@'.$username : (trim((string) $contact?->phone) ?: 'New message'));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Current user ki sab notifications read mark karta hai.
    public function markAllRead(Request $request): JsonResponse
    {
        try {
            $updated = Notification::query()
                ->where('user_id', $request->user()->id)
                ->unread()
                ->update(['read_at' => now()]);

            return response()->json(['updated' => $updated]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
