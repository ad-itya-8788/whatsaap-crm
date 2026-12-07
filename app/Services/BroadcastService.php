<?php

// Ye file campaign audience, recipients, scheduling aur retries ke liye hai.

namespace App\Services;

use App\Exceptions\MessagingException;
use App\Jobs\DispatchBroadcastRecipients;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

class BroadcastService
{
    private const RECIPIENT_BATCH_SIZE = 500;

    public function __construct(private TemplateHeaderMediaService $templateMedia) {}

    private function recipientBatchSize(): int
    {
        try {
            return min(max((int) config('broadcasts.batch_size', self::RECIPIENT_BATCH_SIZE), 100), 1000);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function create(
        array $data,
        ?int $userId,
        bool $start = false,
        array $recipientValues = [],
        array $recipientNames = [],
        ?ApiKey $apiKey = null,
    ): Broadcast
    {
        try {
            $ownerId = AccountContext::currentOwnerId();
            if ($userId && (int) auth()->id() !== $userId) {
                $ownerId = User::query()->find($userId)?->accountOwnerId();
            }
            if (! $ownerId) {
                throw new MessagingException('The broadcast workspace could not be resolved.', 403);
            }

            return AccountContext::runFor((int) $ownerId, function () use (
                $data,
                $userId,
                $start,
                $recipientValues,
                $recipientNames,
                $apiKey,
                $ownerId,
            ): Broadcast {
                $sourceAudience = $data['audience'] ?? ['type' => 'all'];
                $personalization = $data['personalization'] ?? [];
                $template = MessageTemplate::query()->where('owner_id', $ownerId)->find($data['template_id']);
                if (! $template) {
                    throw new MessagingException('The selected template does not belong to this workspace.', 422);
                }
                if ($start) {
                    $this->assertReady($template);
                }

                $attributes = [
                    'owner_id' => $ownerId,
                    'user_id' => $userId,
                    'template_id' => $data['template_id'],
                    'name' => $data['name'],
                    'status' => 'draft',
                    'scheduled_at' => $data['scheduled_at'] ?? null,
                    'audience' => $this->normalizeAudience($sourceAudience),
                    'personalization' => $personalization,
                ];

                [$broadcast, $prepared] = DB::transaction(function () use (
                    $attributes,
                    $sourceAudience,
                    $template,
                    $personalization,
                    $recipientValues,
                    $recipientNames,
                    $apiKey,
                    $start,
                ): array {
                    $broadcast = Broadcast::create($attributes);
                    $this->persistRecipients(
                        $broadcast,
                        $sourceAudience,
                        $template,
                        $personalization,
                        $recipientValues,
                        $recipientNames,
                        $apiKey,
                    );
                    $this->refreshCounters($broadcast);

                    if (! $start) {
                        return [$broadcast->refresh(), false];
                    }

                    $this->assertAudienceMatched($broadcast);
                    $this->assertPhoneAudienceOptIn($broadcast->audience ?: []);

                    return $this->prepare($broadcast->setRelation('template', $template));
                });

                if ($prepared && $broadcast->status === 'queued') {
                    $this->dispatchJobs($broadcast);
                }

                return $broadcast;
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function sendToPhones(
        MessageTemplate $template,
        string $name,
        array $recipients,
        ?int $userId,
        array $personalization = [],
        ?ApiKey $apiKey = null,
        array $recipientNames = [],
        bool $optInConfirmed = false,
    ): Broadcast
    {
        try {
            return $this->create([
                'name' => $name,
                'template_id' => $template->id,
                'audience' => [
                    'type' => 'csv',
                    'phones' => implode("\n", array_keys($recipients)),
                    'opt_in_confirmed' => $optInConfirmed,
                ],
                'personalization' => $personalization,
            ], $userId, true, $recipients, $recipientNames, $apiKey);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function backfillLegacyRecipients(bool $dryRun = false): array
    {
        try {
            $result = ['scanned' => 0, 'valid' => 0, 'migrated' => 0, 'incomplete' => 0, 'failed' => 0];
            Broadcast::query()
                ->withoutGlobalScope('account')
                ->select(['id', 'owner_id', 'audience'])
                ->orderBy('id')
                ->chunkById(25, function (Collection $broadcasts) use (&$result, $dryRun): void {
                    foreach ($broadcasts as $broadcast) {
                        $audience = $broadcast->audience ?: [];
                        if (! array_key_exists('phones', $audience)) {
                            continue;
                        }

                        $result['scanned']++;
                        try {
                            $outcome = AccountContext::runFor(
                                (int) $broadcast->owner_id,
                                fn () => $this->backfillLegacyBroadcast((int) $broadcast->id, $dryRun),
                            );
                            if ($outcome['complete']) {
                                $result[$dryRun ? 'valid' : 'migrated']++;
                            } else {
                                $result['incomplete']++;
                            }
                        } catch (\Throwable $unexpectedError) {
                            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                            Log::error('broadcast.backfill.failed', [
                                'broadcast_id' => $broadcast->id,
                                'exception_type' => $unexpectedError::class,
                            ]);
                            $result['failed']++;
                        }
                    }
                });

            return $result;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function backfillLegacyBroadcast(int $broadcastId, bool $dryRun): array
    {
        try {
            $broadcast = Broadcast::query()->withoutGlobalScope('account')
                ->where('owner_id', AccountContext::currentOwnerId())
                ->findOrFail($broadcastId);
            $sourceAudience = $broadcast->audience ?: [];
            $sourceAudience['type'] = 'csv';
            $import = $this->parsePhoneImport($sourceAudience);
            if ($dryRun) {
                return ['complete' => $import['summary']['invalid'] === 0];
            }

            return DB::transaction(function () use ($broadcastId, $sourceAudience, $import): array {
                $broadcast = Broadcast::query()->withoutGlobalScope('account')
                    ->where('owner_id', AccountContext::currentOwnerId())
                    ->whereKey($broadcastId)
                    ->lockForUpdate()
                    ->firstOrFail();
                $template = $broadcast->template;
                $recipientStatus = in_array($broadcast->status, ['draft', 'scheduled', 'sending'], true)
                    ? 'pending'
                    : 'skipped';
                $this->persistRecipients(
                    $broadcast,
                    $sourceAudience,
                    $template,
                    $broadcast->personalization ?: [],
                    newRecipientStatus: $recipientStatus,
                );

                $expected = $mapped = 0;
                $excludeTagIds = array_values(array_filter($sourceAudience['exclude_tag_ids'] ?? []));
                foreach (array_chunk($import['phones'], $this->recipientBatchSize()) as $phoneBatch) {
                    $eligible = $this->lookupPhoneContacts(
                        (int) $broadcast->owner_id,
                        $phoneBatch,
                        $excludeTagIds,
                    )['eligible'];
                    $contactIds = collect($eligible)->pluck('id')->all();
                    $expected += count($contactIds);
                    if ($contactIds) {
                        $mapped += $broadcast->recipients()->whereIn('contact_id', $contactIds)->count();
                    }
                }

                if ($import['summary']['invalid'] > 0 || $mapped !== $expected) {
                    return ['complete' => false];
                }

                $broadcast->update(['audience' => $this->normalizeAudience($sourceAudience)]);
                $this->refreshCounters($broadcast);

                return ['complete' => true];
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function preview(array $audience, int $limit = 5): array
    {
        try {
            $import = ($audience['type'] ?? null) === 'csv'
                ? $this->parsePhoneImport($audience)
                : null;
            $resolved = $this->resolveAudience($audience, $import, $limit);

            return [
                'count' => $resolved['count'],
                'existing_contacts' => $resolved['existing_contacts'],
                'new_contacts' => $resolved['new_contacts'],
                'excluded_contacts' => $resolved['excluded_contacts'],
                'import_summary' => $import['summary'] ?? null,
                'sample' => $resolved['sample'],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function writeRejectedRows(array $audience, $handle): void
    {
        try {
            fputcsv($handle, ['source', 'row', 'phone_number', 'reason']);
            $this->parsePhoneImport($audience, fn (array $row) => fputcsv($handle, array_values($row)));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function send(Broadcast $broadcast, bool $optInConfirmed = false): Broadcast
    {
        try {
            $this->assertReady($broadcast->template);

            return $this->start($broadcast, $optInConfirmed);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function start(Broadcast $broadcast, bool $optInConfirmed = false): Broadcast
    {
        try {
            [$broadcast, $prepared] = $this->prepare($broadcast, false, $optInConfirmed);

            if ($prepared && $broadcast->status === 'queued') {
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
                                [$started, $prepared] = $this->prepare($broadcast, true);
                                if ($prepared && $started->status === 'queued') {
                                    $this->dispatchJobs($started);
                                    $count++;
                                }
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
                if (! Broadcast::query()->whereKey($broadcast->id)->where('status', 'scheduled')->update([
                    'status' => 'failed',
                    'last_error' => $error,
                    'completed_at' => now(),
                ])) {
                    return;
                }

                $broadcast->recipients()->whereIn('status', ['pending', 'queued', 'processing'])->update([
                    'status' => 'failed',
                    'error' => $error,
                    'updated_at' => now(),
                ]);
                $this->refreshCounters($broadcast->fresh());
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
            $queued = DB::transaction(function () use ($broadcast, $status): int {
                $current = Broadcast::query()->whereKey($broadcast->id)->lockForUpdate()->firstOrFail();
                if (in_array($current->status, ['draft', 'scheduled', 'cancelled'], true)) {
                    return 0;
                }

                $recipientQuery = $current->recipients()->where('status', $status);
                if ($status === 'pending') {
                    $recipientQuery->whereNull('message_id');
                }
                if ($status === 'failed') {
                    $recipientQuery->where(function ($query): void {
                        $query->whereNull('message_id')
                            ->orWhereHas('message', fn ($messageQuery) => $messageQuery->where('status', 'failed'));
                    });
                }
                $count = (clone $recipientQuery)->count();
                if ($count === 0) {
                    return 0;
                }
                if ($status === 'failed') {
                    $recipientQuery->update([
                        'status' => 'pending', 'error' => null, 'provider_error' => null, 'message_id' => null,
                        'attempt_version' => DB::raw('attempt_version + 1'),
                        'processing_at' => null,
                    ]);
                }
                $current->recipients()->where('status', 'pending')->update([
                    'status' => 'queued',
                    'updated_at' => now(),
                ]);
                $current->update([
                    'status' => 'queued',
                    'completed_at' => null,
                    'last_error' => null,
                ]);
                $this->refreshCounters($current);

                return $count;
            });
            if ($queued > 0) {
                AccountContext::runFor((int) $broadcast->owner_id, fn () => $this->dispatchJobs($broadcast));
            }

            return $queued;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function pause(Broadcast $broadcast): bool
    {
        try {
            return Broadcast::query()
                ->where('owner_id', $broadcast->owner_id)
                ->whereKey($broadcast->id)
                ->whereIn('status', ['queued', 'sending'])
                ->update(['status' => 'paused']) > 0;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function resumeCampaign(Broadcast $broadcast): int
    {
        try {
            $count = DB::transaction(function () use ($broadcast): int {
                $current = Broadcast::query()
                    ->where('owner_id', $broadcast->owner_id)
                    ->whereKey($broadcast->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                if (! in_array($current->status, ['paused', 'stalled', 'queued', 'sending'], true)) {
                    return 0;
                }

                $current->recipients()
                    ->where('status', 'processing')
                    ->where('processing_at', '<', now()->subSeconds(120))
                    ->update([
                        'status' => 'queued',
                        'processing_at' => null,
                        'updated_at' => now(),
                    ]);
                $current->recipients()
                    ->where('status', 'pending')
                    ->whereNull('message_id')
                    ->update(['status' => 'queued', 'updated_at' => now()]);

                $count = $current->recipients()
                    ->whereIn('status', ['queued', 'processing'])
                    ->count();
                if ($count > 0) {
                    $current->update([
                        'status' => 'queued',
                        'last_error' => null,
                        'completed_at' => null,
                    ]);
                }

                return $count;
            });
            if ($count > 0) {
                AccountContext::runFor((int) $broadcast->owner_id, fn () => $this->dispatchJobs($broadcast));
            }

            return $count;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function cancel(Broadcast $broadcast): bool
    {
        try {
            return DB::transaction(function () use ($broadcast): bool {
                $current = Broadcast::query()
                    ->where('owner_id', $broadcast->owner_id)
                    ->whereKey($broadcast->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                if (! in_array($current->status, ['queued', 'sending', 'paused', 'stalled'], true)) {
                    return false;
                }

                $current->recipients()->whereIn('status', ['pending', 'queued'])->update([
                    'status' => 'skipped',
                    'error' => 'Cancelled before processing.',
                    'updated_at' => now(),
                ]);
                $current->update(['status' => 'cancelled', 'completed_at' => now()]);
                $this->refreshCounters($current);

                return true;
            });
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
            $inFlight = (int) ($counts['pending'] ?? 0)
                + (int) ($counts['queued'] ?? 0)
                + (int) ($counts['processing'] ?? 0);
            if ($total > 0 && $inFlight === 0) {
                $status = self::terminalStatus($total, $failed);
                if ($status !== null && in_array($broadcast->status, ['sending', 'queued'], true)) {
                    Broadcast::query()->whereKey($broadcast->id)
                        ->whereIn('status', ['sending', 'queued'])
                        ->update(['status' => $status, 'completed_at' => now()]);
                }
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function transitionRecipientStatus(
        BroadcastRecipient $recipient,
        string $newStatus,
        array $attributes = [],
    ): ?BroadcastRecipient {
        try {
            return DB::transaction(function () use ($recipient, $newStatus, $attributes): ?BroadcastRecipient {
                $current = BroadcastRecipient::query()
                    ->where('owner_id', $recipient->owner_id)
                    ->where('broadcast_id', $recipient->broadcast_id)
                    ->whereKey($recipient->id)
                    ->lockForUpdate()
                    ->first();
                if (! $current) {
                    return null;
                }

                $oldCounts = self::statusCounters((string) $current->status);
                $newCounts = self::statusCounters($newStatus);
                $current->update(array_merge($attributes, ['status' => $newStatus]));

                $changes = [];
                foreach ($newCounts as $column => $value) {
                    $delta = $value - $oldCounts[$column];
                    if ($delta !== 0) {
                        $changes[$column] = $delta;
                    }
                }
                if ($changes !== []) {
                    $broadcastQuery = Broadcast::query()
                        ->where('owner_id', $recipient->owner_id)
                        ->whereKey($recipient->broadcast_id);
                    foreach ($changes as $column => $delta) {
                        $delta > 0
                            ? $broadcastQuery->increment($column, $delta)
                            : $broadcastQuery->decrement($column, abs($delta));
                    }
                }

                if (in_array($newStatus, ['sent', 'delivered', 'read', 'replied', 'failed', 'skipped'], true)) {
                    $this->completeIfFinished((int) $recipient->broadcast_id, (int) $recipient->owner_id);
                }

                return $current->refresh();
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function claimRecipient(BroadcastRecipient $recipient): ?BroadcastRecipient
    {
        try {
            return DB::transaction(function () use ($recipient): ?BroadcastRecipient {
                $broadcast = Broadcast::query()
                    ->where('owner_id', $recipient->owner_id)
                    ->whereKey($recipient->broadcast_id)
                    ->lockForUpdate()
                    ->first();
                if (! $broadcast || ! in_array($broadcast->status, ['queued', 'sending'], true)) {
                    return null;
                }

                $current = BroadcastRecipient::query()
                    ->where('owner_id', $recipient->owner_id)
                    ->where('broadcast_id', $recipient->broadcast_id)
                    ->whereKey($recipient->id)
                    ->whereIn('status', ['queued', 'pending'])
                    ->lockForUpdate()
                    ->first();
                if (! $current) {
                    return null;
                }

                $current->update([
                    'status' => 'processing',
                    'processing_at' => now(),
                    'attempt_count' => DB::raw('attempt_count + 1'),
                ]);
                if ($broadcast->status === 'queued') {
                    $broadcast->update([
                        'status' => 'sending',
                        'started_at' => $broadcast->started_at ?: now(),
                        'last_error' => null,
                    ]);
                }

                return $current->refresh();
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function completeIfFinished(int $broadcastId, int $ownerId): void
    {
        try {
            $broadcast = Broadcast::query()
                ->where('owner_id', $ownerId)
                ->whereKey($broadcastId)
                ->whereIn('status', ['queued', 'sending'])
                ->first();
            if (! $broadcast || $broadcast->recipients()
                ->whereIn('status', ['pending', 'queued', 'processing'])
                ->exists()) {
                return;
            }

            $status = self::terminalStatus((int) $broadcast->total, (int) $broadcast->failed);
            if ($status) {
                $broadcast->update(['status' => $status, 'completed_at' => now()]);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private static function statusCounters(string $status): array
    {
        return [
            'sent' => in_array($status, ['sent', 'delivered', 'read', 'replied'], true) ? 1 : 0,
            'delivered' => in_array($status, ['delivered', 'read', 'replied'], true) ? 1 : 0,
            'read' => in_array($status, ['read', 'replied'], true) ? 1 : 0,
            'replied' => $status === 'replied' ? 1 : 0,
            'failed' => $status === 'failed' ? 1 : 0,
        ];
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

    private function prepare(Broadcast $broadcast, bool $scheduledDue = false, bool $optInConfirmed = false): array
    {
        try {
            return DB::transaction(function () use ($broadcast, $scheduledDue, $optInConfirmed): array {
                $current = Broadcast::query()->whereKey($broadcast->id)->lockForUpdate()->firstOrFail();
                if ($current->status !== ($scheduledDue ? 'scheduled' : 'draft')) {
                    return [$current, false];
                }

                $audience = $current->audience ?: [];
                if ($optInConfirmed && ($audience['type'] ?? null) === 'csv') {
                    $audience['opt_in_confirmed'] = true;
                    $current->audience = $audience;
                }
                $this->assertPhoneAudienceOptIn($audience);
                $this->assertAudienceMatched($current);

                if (! $scheduledDue && $current->scheduled_at && $current->scheduled_at->isFuture()) {
                    $current->update(['status' => 'scheduled', 'audience' => $audience]);

                    return [$current->refresh(), true];
                }

                $current->recipients()
                    ->where('status', 'pending')
                    ->update(['status' => 'queued', 'updated_at' => now()]);
                $current->update([
                    'status' => 'queued',
                    'audience' => $audience,
                    'completed_at' => null,
                    'last_error' => null,
                ]);
                $this->refreshCounters($current);

                return [$current->refresh(), true];
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function dispatchJobs(Broadcast $broadcast): void
    {
        try {
            Queue::push(new DispatchBroadcastRecipients((int) $broadcast->id, (int) $broadcast->owner_id));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            Broadcast::query()
                ->where('owner_id', $broadcast->owner_id)
                ->whereKey($broadcast->id)
                ->where('status', 'queued')
                ->update([
                    'status' => 'stalled',
                    'last_error' => 'Unable to enqueue broadcast recipients: '.$unexpectedError->getMessage(),
                ]);
            throw $unexpectedError;
        }
    }

    public function dispatchRecipients(Broadcast $broadcast): void
    {
        try {
            $config = WhatsappConfig::query()
                ->where('owner_id', $broadcast->owner_id)
                ->where('status', 'connected')
                ->latest('id')
                ->first();

            $lastId = 0;
            do {
                $fresh = Broadcast::query()->where('owner_id', $broadcast->owner_id)->find($broadcast->id);
                if (! $fresh || ! in_array($fresh->status, ['queued', 'sending'], true)) {
                    break;
                }

                $recipients = $broadcast->recipients()
                    ->whereIn('status', ['queued', 'pending'])
                    ->whereNull('message_id')
                    ->where('id', '>', $lastId)
                    ->orderBy('id')
                    ->limit($this->recipientBatchSize())
                    ->get(['id', 'owner_id', 'broadcast_id']);
                if ($recipients->isEmpty()) {
                    break;
                }

                $lastId = (int) $recipients->last()->id;
                $jobs = $recipients->map(fn (BroadcastRecipient $recipient) => new SendBroadcastRecipient(
                    $recipient->id,
                    (int) $broadcast->owner_id,
                    $config?->id,
                    $config?->phone_number_id,
                ))->all();
                Queue::bulk($jobs);
            } while (true);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function resolveAudience(array $audience, ?array $import = null, int $limit = 5): array
    {
        try {
            if (($audience['type'] ?? 'all') !== 'csv') {
                $query = $this->audienceContactQuery($audience);
                $count = (clone $query)->count('contacts.id');
                $sample = $query->limit($limit)->get([
                    'contacts.id', 'contacts.name', 'contacts.phone', 'contacts.phone_normalized',
                ])->map(fn (Contact $contact) => [
                    'id' => $contact->id,
                    'name' => $contact->name,
                    'phone' => $contact->phone,
                ])->values()->all();

                return [
                    'count' => $count,
                    'existing_contacts' => $count,
                    'new_contacts' => 0,
                    'excluded_contacts' => 0,
                    'sample' => $sample,
                ];
            }

            $phones = $import['phones'] ?? $this->parsePhones($audience);
            $excludeTagIds = array_values(array_filter($audience['exclude_tag_ids'] ?? []));
            $count = $existingCount = $newCount = $excludedCount = 0;
            $sample = [];
            foreach (array_chunk($phones, $this->recipientBatchSize()) as $phoneBatch) {
                $found = $this->lookupPhoneContacts((int) AccountContext::currentOwnerId(), $phoneBatch, $excludeTagIds);
                foreach ($phoneBatch as $phone) {
                    if (isset($found['all'][$phone]) && ! isset($found['eligible'][$phone])) {
                        $excludedCount++;
                        continue;
                    }

                    $contact = $found['eligible'][$phone] ?? null;
                    if ($contact) {
                        $existingCount++;
                    } else {
                        $newCount++;
                    }
                    $count++;
                    if (count($sample) < $limit) {
                        $sample[] = [
                            'id' => $contact?->id,
                            'name' => $contact?->name,
                            'phone' => $contact?->phone ?: '+'.$phone,
                        ];
                    }
                }
            }

            return [
                'count' => $count,
                'existing_contacts' => $existingCount,
                'new_contacts' => $newCount,
                'excluded_contacts' => $excludedCount,
                'sample' => $sample,
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function audienceContactQuery(array $audience): Builder
    {
        try {
            $query = Contact::query()->select([
                'contacts.id', 'contacts.owner_id', 'contacts.name', 'contacts.phone', 'contacts.phone_normalized',
            ]);

            if (($audience['type'] ?? 'all') === 'tags') {
                $tagIds = array_values(array_filter($audience['tag_ids'] ?? []));
                $query->whereHas('tags', fn ($tags) => $tags->whereIn('tags.id', $tagIds));
            }

            $excludeTagIds = array_values(array_filter($audience['exclude_tag_ids'] ?? []));
            if ($excludeTagIds) {
                $query->whereDoesntHave('tags', fn ($tags) => $tags->whereIn('tags.id', $excludeTagIds));
            }

            return $query->orderBy('contacts.id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function lookupPhoneContacts(int $ownerId, array $phones, array $excludeTagIds = []): array
    {
        try {
            if (! $phones) {
                return ['all' => [], 'eligible' => []];
            }

            $lookupPhones = array_map(fn ($phone) => '+'.$phone, $phones);
            $query = Contact::query()
                ->where('contacts.owner_id', $ownerId)
                ->where(function ($matches) use ($phones, $lookupPhones): void {
                    $matches->whereIn('contacts.phone_normalized', $phones)
                        ->orWhereIn('contacts.phone', $lookupPhones);
                });
            if ($excludeTagIds) {
                $query->with(['tags' => fn ($tags) => $tags->whereIn('tags.id', $excludeTagIds)->select('tags.id')]);
            }

            $all = $eligible = [];
            foreach ($query->get([
                'contacts.id', 'contacts.owner_id', 'contacts.name', 'contacts.phone', 'contacts.phone_normalized',
            ]) as $contact) {
                $phone = Phone::normalize($contact->phone_normalized ?: $contact->phone);
                if (! $phone) {
                    continue;
                }
                $all[$phone] ??= $contact;
                if (! $excludeTagIds || $contact->tags->isEmpty()) {
                    $eligible[$phone] ??= $contact;
                }
            }

            return ['all' => $all, 'eligible' => $eligible];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function persistRecipients(
        Broadcast $broadcast,
        array $sourceAudience,
        ?MessageTemplate $template,
        array $personalization,
        array $recipientValues = [],
        array $recipientNames = [],
        ?ApiKey $apiKey = null,
        string $newRecipientStatus = 'pending',
    ): int {
        try {
            if (($sourceAudience['type'] ?? 'all') === 'csv') {
                $phones = $this->parsePhones($sourceAudience);
                $excludeTagIds = array_values(array_filter($sourceAudience['exclude_tag_ids'] ?? []));
                foreach (array_chunk($phones, $this->recipientBatchSize()) as $phoneBatch) {
                    $timestamp = now();
                    $rows = array_map(fn ($phone) => [
                        'owner_id' => $broadcast->owner_id,
                        'phone' => '+'.$phone,
                        'phone_normalized' => $phone,
                        'name' => Contact::providedName($recipientNames[$phone] ?? null, $phone),
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ], $phoneBatch);
                    DB::table('contacts')->insertOrIgnore($rows);

                    $found = $this->lookupPhoneContacts((int) $broadcast->owner_id, $phoneBatch, $excludeTagIds);
                    $this->insertRecipientRows(
                        $broadcast,
                        collect($found['eligible'])->unique('id')->values(),
                        $template,
                        $personalization,
                        $recipientValues,
                        $apiKey,
                        $newRecipientStatus,
                    );
                }
            } else {
                $this->audienceContactQuery($sourceAudience)->chunkById(
                    $this->recipientBatchSize(),
                    fn (Collection $contacts) => $this->insertRecipientRows(
                        $broadcast,
                        $contacts,
                        $template,
                        $personalization,
                        [],
                        $apiKey,
                        $newRecipientStatus,
                    ),
                    'contacts.id',
                );
            }

            return (int) $broadcast->recipients()->count();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function insertRecipientRows(
        Broadcast $broadcast,
        Collection $contacts,
        ?MessageTemplate $template,
        array $personalization,
        array $recipientValues,
        ?ApiKey $apiKey,
        string $newRecipientStatus,
    ): void {
        try {
            if ($contacts->isEmpty()) {
                return;
            }

            $timestamp = now();
            $rows = $contacts->map(function (Contact $contact) use ($broadcast, $template, $personalization, $recipientValues, $timestamp, $newRecipientStatus): array {
                $phone = Phone::normalize($contact->phone_normalized ?: $contact->phone);
                $variables = array_key_exists((string) $phone, $recipientValues)
                    ? array_values($recipientValues[(string) $phone])
                    : ($template ? $this->templateVariables($template, $contact, $personalization) : []);

                return [
                    'owner_id' => $broadcast->owner_id,
                    'broadcast_id' => $broadcast->id,
                    'contact_id' => $contact->id,
                    'variables' => json_encode($variables, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    'status' => $newRecipientStatus,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            })->all();
            DB::table('broadcast_recipients')->insertOrIgnore($rows);

            if ($apiKey) {
                $contactIds = $contacts->pluck('id')->all();
                $broadcast->recipients()
                    ->whereIn('contact_id', $contactIds)
                    ->with('contact:id,name,phone,phone_normalized')
                    ->get(['id', 'contact_id', 'variables'])
                    ->each(function (BroadcastRecipient $recipient) use ($apiKey, $template, $recipientValues): void {
                        $contact = $recipient->contact;
                        $phone = Phone::normalize($contact?->phone_normalized ?: $contact?->phone);
                        if (! $phone) {
                            return;
                        }
                        ApiMessageTracking::start($apiKey, 'broadcast', 'broadcast:'.$recipient->id, [
                            'broadcast_recipient_id' => $recipient->id,
                            'recipient_name' => $contact?->name,
                            'phone' => '+'.$phone,
                            'template_name' => $template?->name,
                            'request_method' => 'POST',
                            'request_endpoint' => '/api/v1/broadcasts',
                        ]);
                    });
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function assertPhoneAudienceOptIn(array $audience): void
    {
        try {
            if (($audience['type'] ?? null) === 'csv'
                && ! filter_var($audience['opt_in_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw new MessagingException('Confirm that every imported recipient has explicitly opted in before scheduling or sending.', 422);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function assertAudienceMatched(Broadcast $broadcast): void
    {
        try {
            if (! $broadcast->recipients()->exists()) {
                throw new MessagingException('No eligible recipients were selected for this broadcast.', 422);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function parsePhones(array $audience): array
    {
        try {
            return $this->parsePhoneImport($audience)['phones'];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function parsePhoneImport(array $audience, ?callable $onRejected = null): array
    {
        try {
            $phones = [];
            $seen = [];
            $summary = [
                'total_rows' => 0,
                'valid' => 0,
                'invalid' => 0,
                'duplicates' => 0,
                'empty' => 0,
                'invalid_examples' => [],
                'rejected_count' => 0,
            ];
            $reject = function (string $source, int $row, string $phone, string $reason) use (&$summary, $onRejected): void {
                $rejected = [
                    'source' => $source,
                    'row' => $row,
                    'phone_number' => $phone,
                    'reason' => $reason,
                ];
                $summary['rejected_count']++;
                if ($onRejected) {
                    $onRejected($rejected);
                }
            };
            $record = function (string $value, int $row, string $source, bool $emptyRow = true) use (&$phones, &$seen, &$summary, &$reject): void {
                $summary['total_rows']++;
                $value = trim($value);
                if ($value === '') {
                    if ($emptyRow) {
                        $summary['empty']++;
                        $reject($source, $row, '', 'Empty row.');
                    } else {
                        $summary['invalid']++;
                        $reject($source, $row, '', 'A phone number is required for this row.');
                        if (count($summary['invalid_examples']) < 10) {
                            $summary['invalid_examples'][] = [
                                'source' => $source,
                                'row' => $row,
                                'reason' => 'A phone number is required for this row.',
                            ];
                        }
                    }

                    return;
                }

                $normalized = Phone::hasNumberFormat($value) ? Phone::normalize($value) : null;
                if (! $normalized || preg_match('/\A[1-9][0-9]{6,14}\z/D', $normalized) !== 1) {
                    $summary['invalid']++;
                    $reject($source, $row, $value, 'Enter 7-15 digits, starting with 1-9; use only phone-number punctuation.');
                    if (count($summary['invalid_examples']) < 10) {
                        $summary['invalid_examples'][] = [
                            'source' => $source,
                            'row' => $row,
                            'reason' => 'Enter 7-15 digits, starting with 1-9; use only phone-number punctuation.',
                        ];
                    }

                    return;
                }

                if (isset($seen[$normalized])) {
                    $summary['duplicates']++;
                    $reject($source, $row, $value, 'Duplicate of a number already included in this import.');

                    return;
                }

                $seen[$normalized] = true;
                $phones[] = $normalized;
                $summary['valid']++;
            };

            $text = (string) ($audience['phones'] ?? '');
            if (trim($text) !== '') {
                $text = preg_replace("/\r\n?/", "\n", $text);
                $lines = explode("\n", trim($text, "\n"));
                foreach ($lines as $lineIndex => $line) {
                    foreach (preg_split('/[;,]/', $line) ?: [] as $value) {
                        $record((string) $value, $lineIndex + 1, 'Pasted numbers');
                    }
                }
            }

            $files = $audience['csv_file'] ?? [];
            $files = $files instanceof UploadedFile ? [$files] : (is_array($files) ? $files : []);
            foreach ($files as $file) {
                if (! $file instanceof UploadedFile || ! $file->isValid()) {
                    continue;
                }

                if (strtolower($file->getClientOriginalExtension()) === 'txt') {
                    $contents = file_get_contents($file->getRealPath());
                    if ($contents === false) {
                        throw new MessagingException('The uploaded file could not be read.', 422);
                    }

                    $contents = preg_replace("/\r\n?/", "\n", $contents);
                    foreach (explode("\n", trim($contents, "\n")) as $lineIndex => $line) {
                        foreach (preg_split('/[;,]/', $line) ?: [] as $value) {
                            $record((string) $value, $lineIndex + 1, $file->getClientOriginalName());
                        }
                    }
                    continue;
                }

                $handle = fopen($file->getRealPath(), 'rb');
                if ($handle === false) {
                    throw new MessagingException('The uploaded CSV could not be read.', 422);
                }

                try {
                    $header = fgetcsv($handle, 0, ',', '"', '');
                    if ($header === false) {
                        throw new MessagingException('Your CSV is empty. Add a phone_number column and recipient rows.', 422);
                    }

                    $phoneColumn = null;
                    $phoneHeaders = ['phone', 'phonenumber', 'mobile', 'mobilenumber', 'whatsapp', 'whatsappnumber', 'number', 'phoneno', 'mobileno'];
                    foreach ($header as $index => $column) {
                        $column = preg_replace('/^\xEF\xBB\xBF/', '', trim((string) $column));
                        $column = preg_replace('/[^a-z0-9]/', '', strtolower($column));
                        if (in_array($column, $phoneHeaders, true)) {
                            $phoneColumn = $index;
                            break;
                        }
                    }

                    if ($phoneColumn === null) {
                        throw new MessagingException('Your CSV needs a phone_number column (or a supported phone/mobile/number alias). Other columns are optional.', 422);
                    }

                    $rowNumber = 1;
                    while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                        $rowNumber++;
                        $isEmptyRow = collect($row)->every(fn ($value) => trim((string) $value) === '');
                        $phone = (string) ($row[$phoneColumn] ?? '');
                        $record($phone, $rowNumber, $file->getClientOriginalName(), $isEmptyRow);
                    }
                } finally {
                    fclose($handle);
                }
            }

            return ['phones' => $phones, 'summary' => $summary];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function normalizeAudience(array $audience): array
    {
        try {
            $type = in_array($audience['type'] ?? null, ['all', 'tags', 'csv'], true)
                ? $audience['type']
                : 'all';
            $normalized = ['type' => $type];

            if ($type === 'tags') {
                $normalized['tag_ids'] = array_values(array_unique(array_map('intval', $audience['tag_ids'] ?? [])));
            }
            $excludeTagIds = array_values(array_unique(array_map('intval', $audience['exclude_tag_ids'] ?? [])));
            if ($excludeTagIds) {
                $normalized['exclude_tag_ids'] = $excludeTagIds;
            }
            if ($type === 'csv' && filter_var($audience['opt_in_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $normalized['opt_in_confirmed'] = true;
            }

            return $normalized;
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
