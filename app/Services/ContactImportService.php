<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Tag;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use App\Support\ContactImportRows;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ContactImportService
{
    public function process(string $importId): void
    {
        $import = DB::table('contact_imports')->where('id', $importId)->where('status', 'queued')->first();
        if (! $import) {
            return;
        }

        if (! DB::table('contact_imports')->where('id', $importId)->where('status', 'queued')
            ->update(['status' => 'processing', 'updated_at' => now()])) {
            return;
        }

        try {
            AccountContext::runFor((int) $import->owner_id, function () use ($import): void {
                $disk = Storage::disk('local');
                $path = $disk->path($import->file_path);
                if (! is_file($path)) {
                    throw new RuntimeException('The uploaded import file is no longer available.');
                }

                $rows = ContactImportRows::readPath($path, $import->file_extension);
                $headers = array_map(fn ($cell) => mb_strtolower(trim((string) $cell)), $rows->current() ?? []);
                if (! in_array('phone', $headers, true)) {
                    throw new RuntimeException('The import file must include a phone column in the first row.');
                }

                $columns = array_flip($headers);
                $result = ['total' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0];
                $errors = [];
                $seen = [];

                foreach ($rows as $rowNumber => $row) {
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
                        $this->importRow($get, $seen, $result, $errors, $rowNumber, (bool) $import->dry_run);
                    } catch (Throwable $error) {
                        BackendExceptionLog::write($error, __METHOD__);
                        $this->importError($result, $errors, $rowNumber, 'Could not import this row.');
                    }

                    if ($result['total'] % 100 === 0) {
                        $this->saveProgress($import->id, $result, $errors);
                    }
                }

                DB::table('contact_imports')->where('id', $import->id)->where('status', 'processing')->update([
                    'status' => 'completed',
                    'total' => $result['total'],
                    'imported' => $result['imported'],
                    'updated' => $result['updated'],
                    'skipped' => $result['skipped'],
                    'errors' => json_encode($errors, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
                $disk->delete($import->file_path);
            });
        } catch (Throwable $error) {
            BackendExceptionLog::write($error, __METHOD__);
            throw $error;
        }
    }

    public function fail(string $importId): void
    {
        $import = DB::table('contact_imports')->where('id', $importId)->first();
        if (! $import) {
            return;
        }

        DB::table('contact_imports')->where('id', $importId)->whereIn('status', ['queued', 'processing'])->update([
            'status' => 'failed',
            'error_message' => 'Import failed. Check that the file is a supported CSV or Excel file and includes a phone column.',
            'updated_at' => now(),
        ]);
        Storage::disk('local')->delete($import->file_path);
    }

    private function saveProgress(string $importId, array $result, array $errors): void
    {
        DB::table('contact_imports')->where('id', $importId)->where('status', 'processing')->update([
            'total' => $result['total'],
            'imported' => $result['imported'],
            'updated' => $result['updated'],
            'skipped' => $result['skipped'],
            'errors' => json_encode($errors, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }

    private function importRow(
        callable $get,
        array &$seen,
        array &$result,
        array &$errors,
        int $rowNumber,
        bool $dryRun,
    ): void {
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
                foreach ($tagNames as $tagName) {
                    $tagIds[] = Tag::firstOrCreate(['name' => mb_substr($tagName, 0, 255)])->id;
                }
                $contact->tags()->syncWithoutDetaching($tagIds);
            }
            return $contact->wasRecentlyCreated;
        }, 3);

        $result[$created ? 'imported' : 'updated']++;
    }

    private function importError(array &$result, array &$errors, int $rowNumber, string $message): void
    {
        $result['skipped']++;
        if (count($errors) < 20) {
            $errors[] = ['row' => $rowNumber, 'message' => $message];
        }
    }
}
