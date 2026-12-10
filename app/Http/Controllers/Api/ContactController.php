<?php

// Ye contacts ki list, search, create, edit, delete, tags, notes aur import/export handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ContactRequest;
use App\Jobs\ImportContacts;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tag;
use App\Support\AccountContext;
use App\Support\SpreadsheetExport;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ContactController extends Controller
{
    // Contacts page ke liye filtered list deta hai.
    public function index(Request $request): JsonResponse
    {
        try {
            $perPage = min(max($request->integer('per_page', 25), 1), 100);
            $filters = $request->validate([
                'search' => ['sometimes', 'nullable', 'string', 'max:255'],
                'tag_ids' => ['sometimes', 'array'],
                'tag_ids.*' => ['integer'],
                'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            ]);

            $query = Contact::query();
            $this->applyFilters($query, $filters);

            $total = (clone $query)->count();
            $paginator = $query->with('tags')->leftJoin('conversations as contact_conversation', function ($join) use ($request): void {
                $join->on('contact_conversation.owner_id', '=', 'contacts.owner_id')
                    ->on('contact_conversation.contact_id', '=', 'contacts.id');
                if (! $request->user()->isOwner()) {
                    $join->where('contact_conversation.inbox_kind', '<>', Conversation::INBOX_TEMPLATE);
                }
            })->orderByDesc('contacts.updated_at')->orderByDesc('contacts.id')->paginate($perPage, [
                'contacts.*', 'contact_conversation.id as conversation_id',
                'contact_conversation.last_message_at as last_interaction_at',
            ], total: $total);
            $totals = Contact::query()
                ->selectRaw('COUNT(*) as total, COUNT(CASE WHEN created_at >= ? THEN 1 END) as recently_added', [now()->subDays(7)])
                ->selectSub(Contact::has('conversations')->selectRaw('COUNT(*)'), 'with_conversation')
                ->selectSub(Tag::query()->selectRaw('COUNT(*)'), 'tags')
                ->first();
            $summary = [
                'total' => (int) $totals->total,
                'with_conversation' => (int) $totals->with_conversation,
                'recently_added' => (int) $totals->recently_added,
                'tags' => (int) $totals->tags,
            ];
            $paginator->setCollection(
                $paginator->getCollection()->map(fn (Contact $contact) => $this->contactPayload($contact) + ['tags_count' => $contact->tags->count()])
            );

            return response()->json($paginator->toArray() + ['summary' => $summary]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Workspace mein naya contact save karta hai.
    public function store(ContactRequest $request): JsonResponse
    {
        try {
            $data = $request->validated();
            $tagIds = $data['tags'] ?? null;
            unset($data['tags']);

            $data['phone_normalized'] = Phone::normalize($data['phone']);

            if (! $data['phone_normalized']) {
                return response()->json(['message' => 'A valid phone number is required.'], 422);
            }

            if (Contact::where('phone_normalized', $data['phone_normalized'])->exists()) {
                return response()->json([
                    'message' => 'A contact with this phone number already exists.',
                    'errors' => ['phone' => ['This phone number is already saved.']],
                ], 422);
            }

            $contact = DB::transaction(function () use ($data, $tagIds) {
                $contact = Contact::create($data);

                if ($tagIds !== null) {
                    $contact->tags()->sync($tagIds);
                }

                return $contact;
            });

            return response()->json($this->contactPayload($contact), 201);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected contact ki details fetch karta hai.
    public function show(Contact $contact): JsonResponse
    {
        try {
            return response()->json($this->contactPayload($contact));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Contact ke notes fetch karta hai.
    public function notes(Contact $contact): JsonResponse
    {
        try {
            return response()->json($contact->notes()->with('user:id,name')->latest()->get());
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Contact par naya note save karta hai.
    public function storeNote(Request $request, Contact $contact): JsonResponse
    {
        try {
            $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
            $note = $contact->notes()->create($data + ['user_id' => $request->user()->id]);

            return response()->json($note->load('user:id,name'), 201);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Contact ka selected note delete karta hai.
    public function destroyNote(Contact $contact, int $note): Response
    {
        try {
            $contact->notes()->findOrFail($note)->delete();

            return response()->noContent();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected contact ki details update karta hai.
    public function update(ContactRequest $request, Contact $contact): JsonResponse
    {
        try {
            $data = $request->validated();
            $tagIds = array_key_exists('tags', $data) ? $data['tags'] : null;
            unset($data['tags']);

            if (array_key_exists('phone', $data)) {
                $data['phone_normalized'] = Phone::normalize($data['phone']);
                if (! $data['phone_normalized']) {
                    return response()->json(['message' => 'A valid phone number is required.'], 422);
                }
                if (Contact::where('phone_normalized', $data['phone_normalized'])->whereKeyNot($contact->id)->exists()) {
                    return response()->json([
                        'message' => 'A contact with this phone number already exists.',
                        'errors' => ['phone' => ['This phone number is already saved.']],
                    ], 422);
                }
            }

            DB::transaction(function () use ($contact, $data, $tagIds) {
                $contact->update($data);

                if ($tagIds !== null) {
                    $contact->tags()->sync($tagIds);
                }
            });

            return response()->json($this->contactPayload($contact));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Selected contact delete karta hai.
    public function destroy(Contact $contact): Response
    {
        try {
            $user = request()->user();
            DB::transaction(function () use ($contact, $user) {
                $contact = Contact::lockForUpdate()->findOrFail($contact->id);
                $conversation = $contact->conversations()->lockForUpdate()->first();
                abort_if($conversation && ! $user->isOwner() && ($conversation->isTemplateOnly()
                    || (int) $conversation->assigned_agent_id !== (int) $user->id), 404);
                $contact->delete();
            }, 3);

            return response()->noContent();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Contact ke chats mein tags sync karta hai.
    public function syncConversationTags(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            return $this->syncTags($request, $conversation->contact);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Contact ke tags sync karta hai.
    public function syncTags(Request $request, Contact $contact): JsonResponse
    {
        try {
            $data = $request->validate([
                'tags' => ['present', 'array'],
                'tags.*' => ['integer', Rule::exists('tags', 'id')->where('owner_id', AccountContext::currentOwnerId())],
            ]);

            DB::transaction(fn () => $contact->tags()->sync($data['tags']));

            return response()->json(['tags' => $contact->load('tags')->tags]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Filtered contacts CSV mein export karta hai.
    public function export(Request $request): StreamedResponse
    {
        try {
            $filters = $request->validate([
                'search' => ['sometimes', 'nullable', 'string', 'max:255'],
                'tag_ids' => ['sometimes', 'array'],
                'tag_ids.*' => ['integer'],
                'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            ]);
            $headers = ['name', 'phone', 'email', 'company', 'tags'];
            $filename = 'contacts-'.now()->toDateString();

            return SpreadsheetExport::download($filename, 'Contacts', function (callable $write) use ($headers, $filters): void {
                $write($headers);
                $contacts = Contact::query()
                    ->select(['id', 'name', 'phone', 'email', 'company'])
                    ->with('tags')
                    ->when($filters, fn (Builder $query) => $this->applyFilters($query, $filters))
                    ->lazyById(250);
                foreach ($contacts as $contact) {
                    $write([$contact->name, $contact->phone, $contact->email, $contact->company, $contact->tags->pluck('name')->implode('; ')]);
                }
            }, $request->query('format') === 'xlsx');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function importTemplate(): StreamedResponse
    {
        return SpreadsheetExport::workbook('contacts-template', [
            'Contacts' => function (callable $write): void {
                $write(['name', 'phone', 'email', 'company', 'tags']);
            },
        ]);
    }

    // CSV se workspace contacts import karta hai.
    public function import(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'file' => ['required', 'file', 'max:2048', 'mimes:csv,txt,xls,xlsx', 'extensions:csv,txt,xls,xlsx'],
                'dry_run' => ['sometimes', 'boolean'],
            ]);

            $file = $validated['file'];
            $ownerId = (int) AccountContext::currentOwnerId();
            $id = (string) Str::uuid();
            $extension = strtolower($file->getClientOriginalExtension());
            $path = $file->storeAs("contact-imports/{$ownerId}", "{$id}.{$extension}", 'local');
            if (! $path) {
                throw new \RuntimeException('Unable to store the contact import file.');
            }

            try {
                DB::table('contact_imports')->insert([
                    'id' => $id,
                    'owner_id' => $ownerId,
                    'requested_by' => (int) $request->user()->id,
                    'file_path' => $path,
                    'file_extension' => $extension,
                    'dry_run' => (bool) ($validated['dry_run'] ?? false),
                    'status' => 'queued',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                ImportContacts::dispatch($id)->onConnection('database');
            } catch (\Throwable $error) {
                Storage::disk('local')->delete($path);
                DB::table('contact_imports')->where('id', $id)->delete();
                throw $error;
            }

            return response()->json(['id' => $id, 'status' => 'queued'], 202);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function importStatus(Request $request, string $importId): JsonResponse
    {
        try {
            $import = DB::table('contact_imports')
                ->where('id', $importId)
                ->where('owner_id', AccountContext::currentOwnerId())
                ->where('requested_by', $request->user()->id)
                ->first();
            abort_unless($import, 404);

            return response()->json([
                'id' => $import->id,
                'status' => $import->status,
                'dry_run' => (bool) $import->dry_run,
                'total' => (int) $import->total,
                'imported' => (int) $import->imported,
                'updated' => (int) $import->updated,
                'skipped' => (int) $import->skipped,
                'errors' => $import->errors ? json_decode($import->errors, true, flags: JSON_THROW_ON_ERROR) : [],
                'error_message' => $import->error_message,
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Contacts query par search aur filters lagata hai.
    private function applyFilters(Builder $query, array $filters): Builder
    {
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function (Builder $builder) use ($search) {
                $builder->where('contacts.name', 'like', "%{$search}%")
                    ->orWhere('contacts.phone', 'like', "%{$search}%")
                    ->orWhere('contacts.phone_normalized', 'like', "%{$search}%")
                    ->orWhere('contacts.wa_user_id', 'like', "%{$search}%")
                    ->orWhere('contacts.email', 'like', "%{$search}%")
                    ->orWhere('contacts.company', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['tag_ids'])) {
            $query->whereHas('tags', fn (Builder $builder) => $builder->whereIn('tags.id', $filters['tag_ids']));
        }

        if (! empty($filters['date_from'])) {
            $query->where('contacts.created_at', '>=', $filters['date_from'].' 00:00:00');
        }

        if (! empty($filters['date_to'])) {
            $query->where('contacts.created_at', '<', \Illuminate\Support\Carbon::parse($filters['date_to'])->addDay()->startOfDay());
        }

        return $query;
    }

    // Contact ko API response ke liye format karta hai.
    private function contactPayload(Contact $contact): array
    {
        try {
            return $contact->loadMissing('tags')->toArray();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

}
