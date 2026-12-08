<?php

// Ye contact tags ki list, create, rename aur delete actions handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tag;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class TagController extends Controller
{
    // Workspace ke contact tags fetch karta hai.
    public function index(): JsonResponse
    {
        try {
            $tags = Tag::query()->withCount('contacts')->orderBy('name')->get()
                ->map(fn (Tag $tag) => [
                    'id' => $tag->id,
                    'name' => $tag->name,
                    'color' => $tag->color,
                    'contacts_count' => $tag->contacts_count,
                    'created_at' => $tag->created_at?->toJSON(),
                ]);

            return response()->json($tags);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Workspace mein naya tag save karta hai.
    public function store(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:255', Rule::unique('tags', 'name')->where('owner_id', AccountContext::currentOwnerId())],
                'color' => ['nullable', 'string', 'max:20'],
            ]);

            return response()->json(Tag::create($data), 201);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected contact tag update karta hai.
    public function update(Request $request, Tag $tag): Response
    {
        try {
            $data = $request->validate([
                'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('tags', 'name')->where('owner_id', AccountContext::currentOwnerId())->ignore($tag->id)],
                'color' => ['nullable', 'string', 'max:20'],
            ]);

            $tag->update($data);

            return response()->noContent();
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected contact tag delete karta hai.
    public function destroy(Tag $tag): Response
    {
        try {
            $tag->delete();

            return response()->noContent();
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
