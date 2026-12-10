<?php

// Ye file chat aur message permissions check karna ke liye hai.

namespace App\Http\Middleware;

use App\Models\Conversation;
use App\Models\Message;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureConversationAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = $request->user();
            if ($user?->isOwner()) {
                return $next($request);
            }

            abort_unless($user, 401);

            $message = $request->route('message');
            $conversation = $request->route('conversation') ?? ($message instanceof Message ? $message->conversation : null);
            $conversation = $conversation instanceof Conversation ? $conversation : Conversation::query()->find($conversation);
            abort_if(! $conversation || $conversation->isTemplateOnly(), 404);
            if ($request->isMethodSafe() && $user->canViewWorkspaceInbox()) {
                return $next($request);
            }
            $assignedAgentId = $conversation->assigned_agent_id;

            if (! $assignedAgentId || (int) $assignedAgentId !== (int) $user->id) {
                abort(404);
            }

            return $next($request);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
