<?php

// Ye contacts ki list, search, create, edit, delete, tags, notes aur import/export handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ContactRequest;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tag;
use App\Support\AccountContext;
use App\Support\ContactImportRows;
use App\Support\CsvExport;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use RuntimeException;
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

            $query = Contact::query()
                ->with('tags')
                ->addSelect([
                    'conversation_id' => Conversation::query()
                        ->select('id')->whereColumn('contact_id', 'contacts.id')->limit(1),
                    'last_interaction_at' => Conversation::query()
                        ->select('last_message_at')->whereColumn('contact_id', 'contacts.id')
                        ->orderByDesc('last_message_at')->limit(1),
                ]);
            $this->applyFilters($query, $filters);

            $paginator = $query->orderByDesc('updated_at')->orderByDesc('id')->paginate($perPage);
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
                abort_if($conversation && ! $user->isOwner() && (int) $conversation->assigned_agent_id !== $user->id, 404);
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
            $filename = 'contacts-'.now()->toDateString().'.csv';

            return response()->streamDownload(function () use ($headers, $filters) {
                try {
                    $handle = fopen('php://output', 'w+');
                    CsvExport::writeRow($handle, $headers);

                    Contact::query()
                        ->select(['id', 'name', 'phone', 'email', 'company'])
                        ->with('tags')
                        ->when($filters, fn (Builder $query) => $this->applyFilters($query, $filters))
                        ->orderBy('id')
                        ->chunkById(250, function ($contacts) use ($handle) {
                            try {
                                foreach ($contacts as $contact) {
                                    CsvExport::writeRow($handle, [
                                        $contact->name,
                                        $contact->phone,
                                        $contact->email,
                                        $contact->company,
                                        $contact->tags->pluck('name')->implode('; '),
                                    ]);
                                }
                            } catch (\Throwable $unexpectedError) {
                                \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                                throw $unexpectedError;
                            }
                        });

                    fclose($handle);
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // CSV se workspace contacts import karta hai.
    public function import(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'file' => ['required', 'file', 'max:2048', 'extensions:csv,txt,xls,xlsx'],
                'dry_run' => ['sometimes', 'boolean'],
            ]);

            $dryRun = (bool) ($validated['dry_run'] ?? false);
            $rows = ContactImportRows::read($validated['file']);
            try {
                $headers = array_map(fn ($cell) => mb_strtolower(trim((string) $cell)), $rows->current() ?? []);
            } catch (SpreadsheetException|RuntimeException $caughtException) {
                \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);
                return response()->json(['message' => 'The import file could not be read. Save it as a CSV or Excel workbook and try again.'], 422);
            }

            if (! in_array('phone', $headers, true)) {
                return response()->json(['message' => 'The import file must include a phone column in the first row.'], 422);
            }

            $columns = array_flip($headers);

            $result = ['total' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0];
            $errors = [];
            $seen = [];

            foreach ($rows as $rowNumber => $row) {
                if ($result['total'] >= ContactImportRows::LIMIT) {
                    break;
                }

                if ($rowNumber === 1) {
                    continue;
                }

                $row = array_map(fn ($cell) => is_string($cell) ? trim($cell) : $cell, $row);
                if (! array_filter($row, fn ($cell) => $cell !== null && $cell !== '')) {
                    continue;
                }

                $result['total']++;
                $get = fn (string $name) => isset($columns[$name]) ? ($row[$columns[$name]] ?? null) : null;

                try {
                    $this->importRow(
                        $row,
                        $get,
                        $seen,
                        $result,
                        $errors,
                        $rowNumber,
                        $dryRun,
                    );
                } catch (\Throwable $e) {
                    \App\Support\BackendExceptionLog::write($e, __METHOD__);
                    $result['skipped']++;
                    if (count($errors) < 20) {
                        $errors[] = ['row' => $rowNumber, 'message' => 'Could not import this row.'];
                    }
                }
            }

            $result['errors'] = $errors;

            return response()->json($result);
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
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('phone_normalized', 'like', "%{$search}%")
                    ->orWhere('wa_user_id', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('company', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['tag_ids'])) {
            $query->whereHas('tags', fn (Builder $builder) => $builder->whereIn('tags.id', $filters['tag_ids']));
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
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

    // CSV ki ek contact row process karta hai.
    private function importRow(
        array $row,
        callable $get,
        array &$seen,
        array &$result,
        array &$errors,
        int $rowNumber,
        bool $dryRun,
    ): void {
        try {
            $phoneRaw = $get('phone');
            if (is_float($phoneRaw)) {
                $phoneRaw = floor($phoneRaw) === $phoneRaw ? sprintf('%.0f', $phoneRaw) : '';
            }
            $phoneRaw = trim((string) $phoneRaw);
            if (str_starts_with($phoneRaw, "'") && Phone::hasNumberFormat(substr($phoneRaw, 1))) {
                $phoneRaw = substr($phoneRaw, 1);
            }
            $normalized = Phone::normalize($phoneRaw);

            if (! $normalized || ! Phone::hasNumberFormat($phoneRaw) || strlen($normalized) < 8 || strlen($normalized) > 15) {
                $this->importError($result, $errors, $rowNumber, 'Missing or invalid phone number.');
                return;
            }

            if (isset($seen[$normalized])) {
                $this->importError($result, $errors, $rowNumber, 'Duplicate phone number in import file.');
                return;
            }
            $seen[$normalized] = true;

            $name = Contact::providedName((string) $get('name'), $normalized);
            $attributes = ['phone' => $phoneRaw];
            foreach (['email', 'company'] as $field) {
                $value = trim((string) $get($field));
                if ($value !== '') {
                    $attributes[$field] = $value;
                }
            }

            if ($dryRun) {
                $existing = Contact::where('phone_normalized', $normalized)->exists();
                $result[$existing ? 'updated' : 'imported']++;

                return;
            }

            $tagNames = preg_split('/[;,|]/', (string) ($get('tags') ?: '')) ?: [];
            $tagNames = array_values(array_unique(array_filter(array_map('trim', $tagNames))));

            $created = DB::transaction(function () use ($normalized, $attributes, $name, $tagNames) {
                $contact = Contact::query()->lockForUpdate()->firstOrCreate(
                    ['phone_normalized' => $normalized],
                    $attributes + ['name' => $name],
                );
                if (! $contact->wasRecentlyCreated) {
                    $contact->update($attributes);
                    $contact->fillMissingName($name);
                }

                if ($tagNames) {
                    $tagIds = [];
                    foreach ($tagNames as $name) {
                        $tagIds[] = Tag::firstOrCreate(['name' => mb_substr($name, 0, 255)])->id;
                    }
                    $contact->tags()->syncWithoutDetaching($tagIds);
                }

                return $contact->wasRecentlyCreated;
            }, 3);

            $result[$created ? 'imported' : 'updated']++;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Rejected import row ke liye error banata hai.
    private function importError(array &$result, array &$errors, int $rowNumber, string $message): void
    {
        try {
            $result['skipped']++;

            if (count($errors) < 20) {
                $errors[] = ['row' => $rowNumber, 'message' => $message];
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
