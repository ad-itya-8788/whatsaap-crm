<?php

// Ye Workspace page ko tags aur quick replies ka summary data deta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\QuickReply;
use App\Models\Tag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkspaceController extends Controller
{
    // Workspace page ke liye tags aur quick replies ka summary deta hai.
    public function summary(Request $request): JsonResponse
    {
        try {
            $quickReplies = QuickReply::query()
                ->where(fn ($query) => $query->where('is_global', true)->orWhere('user_id', $request->user()->id))
                ->count();

            return response()->json([
                'totalTags' => Tag::query()->count(),
                'taggedContacts' => Contact::query()->has('tags')->count(),
                'quickReplies' => $quickReplies,
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
