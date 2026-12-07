<?php

// Ye file campaign audience, recipients, scheduling aur retries ke liye hai.

namespace App\Services;

use App\Exceptions\MessagingException;
use App\Jobs\SendBroadcastRecipient;
use App\Models\ApiKey;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Support\AccountContext;
use App\Support\Phone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BroadcastService
{
    public function __construct(private TemplateHeaderMediaService $templateMedia) {}

    public function create(array $data, ?int $userId, bool $start = false): Broadcast
    {
        try {
            $ownerId = AccountContext::currentOwnerId();
            if ($userId && (int) auth()->id() !== $userId) {
                $ownerId = User::query()->find($userId)?->accountOwnerId();
            }
            $data['audience'] = $this->normalizeAudience($data['audience']);
            $template = $start ? MessageTemplate::query()->where('owner_id', $ownerId)->find($data['template_id']) : null;
            $contacts = null;
            if ($start) {
                $this->assertReady($template);
                $contacts = $this->resolveAudience($data['audience']);
                $this->assertAudienceMatched($contacts);
            }

            $attributes = [
                'owner_id' => $ownerId,
                'user_id' => $userId,
                'template_id' => $data['template_id'],
                'name' => $data['name'],
                'status' => 'draft',
                'scheduled_at' => $data['scheduled_at'] ?? null,
                'audience' => $data['audience'],
                'personalization' => $data['personalization'] ?? [],
            ];

            if (! $start) {
                return Broadcast::create($attributes);
            }

            [$broadcast, $prepared] = DB::transaction(function () use ($attributes, $template, $contacts) {
                $broadcast = Broadcast::create($attributes);

                return $this->prepare($broadcast->setRelation('template', $template), $contacts);
            });

            if ($prepared && $broadcast->status === 'sending') {
                $this->dispatchJobs($broadcast);
            }

            return $broadcast;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function sendToPhones(MessageTemplate $template, string $name, array $recipients, ?int $userId, array $personalization = [], ?ApiKey $apiKey = null, array $recipientNames = []): Broadcast
    {
        try {
            $this->assertReady($template);

            $broadcast = DB::transaction(function () use ($template, $name, $recipients, $userId, $personalization, $apiKey, $recipientNames) {
                $broadcast = $this->create([
                    'name' => $name,
                    'template_id' => $template->id,
                    'audience' => ['type' => 'csv', 'phones' => implode("\n", array_keys($recipients))],
                    'personalization' => $personalization,
                ], $userId);

                foreach ($recipients as $digits => $values) {
                    $contact = Contact::firstOrCreate(['phone_normalized' => (string) $digits], [
                        'owner_id' => $template->owner_id,
                        'phone' => '+'.$digits,
                        'name' => Contact::providedName($recipientNames[$digits] ?? null, (string) $digits),
                    ]);
                    $recipient = $broadcast->recipients()->create(['owner_id' => $broadcast->owner_id, 'contact_id' => $contact->id, 'variables' => $values]);
                    if ($apiKey) {
                        ApiMessageTracking::start($apiKey, 'broadcast', 'broadcast:'.$recipient->id, [
                            'broadcast_recipient_id' => $recipient->id,
                            'recipient_name' => $recipientNames[$digits] ?? $contact->name,
                            'phone' => '+'.$digits,
                            'template_name' => $template->name,
                            'request_method' => 'POST',
                            'request_endpoint' => '/api/v1/broadcasts',
                        ]);
                    }
                }

                $count = $broadcast->recipients()->count();
                $broadcast->update(['status' => $count ? 'sending' : 'sent', 'total' => $count]);

                return $broadcast;
            });

            $this->dispatchJobs($broadcast);

            return $broadcast;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function preview(array $audience, int $limit = 5): array
    {
        try {
            $contacts = $this->resolveAudience($audience);

            return [
                'count' => $contacts->count(),
                'existing_contacts' => $contacts->filter(fn (Contact $contact) => $contact->exists)->count(),
                'new_contacts' => $contacts->filter(fn (Contact $contact) => ! $contact->exists)->count(),
                'sample' => $contacts->take($limit)->map(fn (Contact $contact) => [
                    'id' => $contact->id,
                    'name' => $contact->name,
                    'phone' => $contact->phone,
                ])->values()->all(),
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function send(Broadcast $broadcast): Broadcast
    {
        try {
            $this->assertReady($broadcast->template);

            return $this->start($broadcast);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function start(Broadcast $broadcast, ?Collection $contacts = null): Broadcast
    {
        try {
            [$broadcast, $prepared] = $this->prepare($broadcast, $contacts);

            if ($prepared && $broadcast->status === 'sending') {
                $this->dispatchJobs($broadcast);
            }

            return $broadcast;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function dispatchScheduled(): int
    {
        try {
            $count = 0;

            Broadcast::query()
                ->withoutGlobalScope('account')
                ->where('status', 'scheduled')
                ->whereNotNull('scheduled_at')
                ->where('scheduled_at', '<=', now())
                ->each(function (Broadcast $broadcast) use (&$count) {
                    try {
                        $owner = User::find($broadcast->owner_id);
                        if (! $owner?->is_active || ! $owner->isOwner()) {
                            return;
                        }

                        AccountContext::runFor((int) $broadcast->owner_id, function () use ($broadcast, &$count) {
                            try {
                                $this->assertReady($broadcast->template);
                            } catch (MessagingException $exception) {
                                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                                if ($exception->status >= 500) {
                                    Log::warning('broadcast.scheduled.preflight_retry', [
                                        'broadcast_id' => $broadcast->id,
                                        'error' => $exception->getMessage(),
                                    ]);
                                } else {
                                    $this->failScheduled($broadcast, $exception->getMessage());
                                }

                                return;
                            }

                            if ($broadcast->recipients()->exists()) {
                                if (Broadcast::query()->whereKey($broadcast->id)->where('status', 'scheduled')->update(['status' => 'sending'])) {
                                    $this->dispatchJobs($broadcast);
                                    $count++;
                                }

                                return;
                            }

                            [$started, $prepared] = $this->prepare($broadcast, null, true);
                            if ($prepared && $started->status === 'sending') {
                                $this->dispatchJobs($started);
                                $count++;
                            }
                        });
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });

            return $count;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function failScheduled(Broadcast $broadcast, string $error): void
    {
        try {
            DB::transaction(function () use ($broadcast, $error): void {
                if (Broadcast::query()->whereKey($broadcast->id)->where('status', 'scheduled')->update(['status' => 'sending'])) {
                    $broadcast->recipients()->where('status', 'pending')->update(['status' => 'failed', 'error' => $error]);
                    $this->refreshCounters($broadcast->fresh());
                }
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function retry(Broadcast $broadcast, string $status = 'failed'): int
    {
        try {
            $this->assertReady($broadcast->template);
            $ids = DB::transaction(function () use ($broadcast, $status) {
                $current = Broadcast::query()->whereKey($broadcast->id)->lockForUpdate()->firstOrFail();
                if (in_array($current->status, ['draft', 'scheduled'], true)) {
                    return [];
                }

                $recipientQuery = $current->recipients()->where('status', $status);
                if ($status === 'pending') {
                    $recipientQuery->whereNull('message_id');
                }
                $recipients = $recipientQuery->lockForUpdate()->get();
                if ($recipients->isEmpty()) {
                    return [];
                }
                if ($status === 'failed') {
                    $current->recipients()->whereIn('id', $recipients->modelKeys())->update([
                        'status' => 'pending', 'error' => null, 'provider_error' => null, 'message_id' => null,
                        'attempt_version' => DB::raw('attempt_version + 1'),
                    ]);
                }
                $current->update(['status' => 'sending']);
                $this->refreshCounters($current);

                return $recipients->modelKeys();
            });
            $config = WhatsappConfig::query()->where('status', 'connected')->first();
            foreach ($ids as $id) {
                SendBroadcastRecipient::dispatch($id, (int) $broadcast->owner_id, $config?->id, $config?->phone_number_id);
            }

            return count($ids);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function refreshCounters(Broadcast $broadcast): void
    {
        try {
            $counts = $broadcast->recipients()
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');

            $broadcast->update([
                'total' => $counts->sum(),
                'sent' => (int) ($counts['sent'] ?? 0) + (int) ($counts['delivered'] ?? 0) + (int) ($counts['read'] ?? 0) + (int) ($counts['replied'] ?? 0),
                'delivered' => (int) ($counts['delivered'] ?? 0) + (int) ($counts['read'] ?? 0) + (int) ($counts['replied'] ?? 0),
                'read' => (int) ($counts['read'] ?? 0) + (int) ($counts['replied'] ?? 0),
                'replied' => (int) ($counts['replied'] ?? 0),
                'failed' => (int) ($counts['failed'] ?? 0),
            ]);

            $total = (int) $counts->sum();
            $failed = (int) ($counts['failed'] ?? 0);
            $inFlight = (int) ($counts['pending'] ?? 0) + (int) ($counts['processing'] ?? 0);
            if ($total > 0 && $inFlight === 0) {
                $status = self::terminalStatus($total, $failed);
                if ($status !== null) {
                    Broadcast::query()->whereKey($broadcast->id)->where('status', 'sending')->update(['status' => $status]);
                }
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function terminalStatus(int $total, int $failed): ?string
    {
        if ($total <= 0) {
            return null;
        }

        return $failed === $total
            ? 'failed'
            : ($failed > 0 ? 'completed_with_failures' : 'completed');
    }

    public function templateVariables(MessageTemplate $template, Contact $contact, array $personalization): array
    {
        try {
            $values = [];
            preg_match_all('/\{\{\s*(\d+)\s*\}\}/', (string) $template->body_text, $matches);

            foreach ($matches[1] as $position) {
                $config = $personalization[$position] ?? $personalization[(int) $position] ?? null;
                $values[$position] = $this->resolveVariable($contact, $config);
            }

            ksort($values, SORT_NUMERIC);

            return $values;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function assertReady(?MessageTemplate $template): void
    {
        try {
            if (! $template || ! $template->isApproved()) {
                throw new MessagingException('Only an approved WhatsApp template can be used in a broadcast.', 422);
            }

            if ($template->mediaHeaderType()) {
                $config = WhatsappConfig::query()->where('owner_id', $template->owner_id)->latest('id')->first();
                if (! $config || $config->status !== 'connected' || ! $config->access_token || ! $config->phone_number_id) {
                    throw new MessagingException('Connect WhatsApp before sending a broadcast with a media header.');
                }

                $this->templateMedia->resolve($template, $config);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function prepare(Broadcast $broadcast, ?Collection $contacts = null, bool $scheduledDue = false): array
    {
        try {
            $contacts ??= $this->resolveAudience($broadcast->audience);
            $this->assertAudienceMatched($contacts);
            $this->assertPhoneAudienceOptIn($broadcast->audience ?: [], $contacts);
            $template = $broadcast->template;
            $personalization = $broadcast->personalization ?: [];
            $scheduledForLater = ! $scheduledDue && $broadcast->scheduled_at && $broadcast->scheduled_at->isFuture();

            return DB::transaction(function () use ($broadcast, $contacts, $template, $personalization, $scheduledDue, $scheduledForLater) {
                $broadcast = Broadcast::query()->whereKey($broadcast->id)->lockForUpdate()->firstOrFail();
                if ($broadcast->status !== ($scheduledDue ? 'scheduled' : 'draft')) {
                    return [$broadcast, false];
                }

                if ($scheduledForLater) {
                    $broadcast->update(['status' => 'scheduled']);

                    return [$broadcast->refresh(), true];
                }

                $contacts = $contacts->map(function (Contact $contact) use ($broadcast) {
                    if ($contact->exists) {
                        return $contact;
                    }

                    $phone = Phone::normalize($contact->phone_normalized ?: $contact->phone);
                    if (! $phone) {
                        throw new MessagingException('A pasted recipient has an invalid phone number.', 422);
                    }

                    return Contact::query()->firstOrCreate(
                        ['owner_id' => (int) $broadcast->owner_id, 'phone_normalized' => $phone],
                        ['phone' => '+'.$phone, 'name' => Contact::providedName($contact->name, $phone)],
                    );
                })->unique('id')->values();

                $timestamp = now();
                foreach ($contacts->unique('id')->chunk(250) as $chunk) {
                    $existing = $broadcast->recipients()
                        ->whereIn('contact_id', $chunk->pluck('id'))->pluck('contact_id')->flip();
                    $rows = $chunk->reject(fn (Contact $contact) => $existing->has($contact->id))
                        ->map(fn (Contact $contact) => [
                            'owner_id' => $broadcast->owner_id,
                            'broadcast_id' => $broadcast->id,
                            'contact_id' => $contact->id,
                            'variables' => json_encode($template ? $this->templateVariables($template, $contact, $personalization) : [], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                            'status' => 'pending',
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ])->values()->all();
                    if ($rows) {
                        $broadcast->recipients()->insert($rows);
                    }
                }

                $isScheduled = $broadcast->scheduled_at && $broadcast->scheduled_at->isFuture();

                $broadcast->update([
                    'status' => $isScheduled ? 'scheduled' : 'sending',
                ]);
                $this->refreshCounters($broadcast);

                return [$broadcast->refresh(), true];
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function dispatchJobs(Broadcast $broadcast): void
    {
        try {
            $config = WhatsappConfig::query()->where('status', 'connected')->first();
            $broadcast->recipients()
                ->where('status', 'pending')
                ->select('id')
                ->eachById(fn (BroadcastRecipient $recipient) => SendBroadcastRecipient::dispatch(
                    $recipient->id, (int) $broadcast->owner_id, $config?->id, $config?->phone_number_id,
                ));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function resolveAudience(array $audience): Collection
    {
        try {
            $type = $audience['type'] ?? 'all';

            $query = Contact::query();

            if ($type === 'tags') {
                $tagIds = array_values(array_filter($audience['tag_ids'] ?? []));
                $query->whereHas('tags', fn ($query) => $query->whereIn('tags.id', $tagIds));
            } elseif ($type === 'csv') {
                $phones = $this->parsePhones($audience);
                $query->where(function ($query) use ($phones) {
                    try {
                        $query->whereIn('phone_normalized', $phones)
                                ->orWhereIn('phone', $phones);
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });
            }

            $excludeTagIds = array_values(array_filter($audience['exclude_tag_ids'] ?? []));
            if ($excludeTagIds) {
                $query->whereDoesntHave('tags', fn ($query) => $query->whereIn('tags.id', $excludeTagIds));
            }

            return $query->orderBy('id')->get();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function parsePhones(array $audience): array
    {
        try {
            $text = (string) ($audience['phones'] ?? '');
            $files = $audience['csv_file'] ?? [];
            $files = $files instanceof UploadedFile ? [$files] : (is_array($files) ? $files : []);
            $phones = collect(preg_split('/[\r\n,;]+/', $text) ?: [])
                ->map(fn ($phone) => Phone::normalize(trim($phone)))
                ->filter()
                ->values()
                ->all();

            foreach ($files as $file) {
                if ($file instanceof UploadedFile && $file->isValid()) {
                    if (strtolower($file->getClientOriginalExtension()) === 'txt') {
                        $contents = file_get_contents($file->getRealPath());
                        $phones = array_merge($phones, collect(preg_split('/[\r\n,;]+/', (string) $contents) ?: [])
                            ->map(fn ($phone) => Phone::normalize(trim($phone)))
                            ->filter()
                            ->values()
                            ->all());
                        continue;
                    }

                    $handle = fopen($file->getRealPath(), 'rb');
                    if ($handle === false) {
                        throw new MessagingException('The uploaded CSV could not be read.', 422);
                    }

                    try {
                        $firstRow = fgetcsv($handle, 0, ',', '"', '');
                        if ($firstRow === false) {
                            continue;
                        }

                        $phoneColumn = null;
                        $phoneHeaders = ['phone', 'phonenumber', 'mobile', 'mobilenumber', 'whatsapp', 'whatsappnumber', 'number', 'phoneno', 'mobileno'];
                        foreach ($firstRow as $index => $header) {
                            $header = preg_replace('/^\xEF\xBB\xBF/', '', trim((string) $header));
                            $header = preg_replace('/[^a-z0-9]/', '', strtolower($header));
                            if (in_array($header, $phoneHeaders, true)) {
                                $phoneColumn = $index;
                                break;
                            }
                        }

                        if ($phoneColumn !== null) {
                            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                                $phone = trim((string) ($row[$phoneColumn] ?? ''));
                                $normalized = Phone::normalize($phone);
                                if ($normalized) {
                                    $phones[] = $normalized;
                                }
                            }
                            continue;
                        }

                        $firstRowContainsOnlyPhones = collect($firstRow)
                            ->filter(fn ($value) => trim((string) $value) !== '')
                            ->every(fn ($value) => Phone::hasNumberFormat(trim((string) $value)));
                        if (! $firstRowContainsOnlyPhones) {
                            throw new MessagingException('Your CSV needs a phone_number column. All other columns are optional.', 422);
                        }

                        foreach ($firstRow as $value) {
                            $normalized = Phone::normalize(trim((string) $value));
                            if ($normalized) {
                                $phones[] = $normalized;
                            }
                        }
                        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                            foreach ($row as $value) {
                                $value = trim((string) $value);
                                if (Phone::hasNumberFormat($value)) {
                                    $normalized = Phone::normalize($value);
                                    if ($normalized) {
                                        $phones[] = $normalized;
                                    }
                                }
                            }
                        }
                    } finally {
                        fclose($handle);
                    }
                }
            }

            return collect($phones)
                ->unique()
                ->values()
                ->all();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function normalizeAudience(array $audience): array
    {
        try {
            if (($audience['type'] ?? null) === 'csv') {
                $audience['phones'] = implode("\n", $this->parsePhones($audience));
            }

            unset($audience['csv_file']);

            return $audience;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function assertAudienceMatched(Collection $contacts): void
    {
        try {
            if ($contacts->isEmpty()) {
                throw new MessagingException(
                    'No existing contacts matched this audience. Import the phone numbers into Contacts first, or choose another audience.',
                    422,
                );
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function resolveVariable(Contact $contact, mixed $config): string
    {
        try {
            if (! is_array($config)) {
                return '';
            }

            $source = $config['source'] ?? 'static';

            if ($source === 'static') {
                return (string) ($config['value'] ?? '');
            }

            if ($source === 'field') {
                $field = (string) ($config['value'] ?? '');

                return (string) ($contact->{$field} ?? '');
            }

            return '';
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
