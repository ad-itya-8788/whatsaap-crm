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
use App\Models\EnquiryApiLog;
use App\Models\MessageTemplate;
use App\Models\Tag;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Support\AccountContext;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

class BroadcastService
{
    private const RECIPIENT_BATCH_SIZE = 500;

    private const CONTACT_COLUMNS = [
        'contacts.id', 'contacts.owner_id', 'contacts.name', 'contacts.phone', 'contacts.phone_normalized',
        'contacts.email', 'contacts.company',
    ];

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
                $submissionId = $data['submission_id'] ?? null;
                $submission = $submissionId && $userId
                    ? ['owner_id' => $ownerId, 'user_id' => $userId, 'submission_id' => strtolower($submissionId)]
                    : [];
                if ($submission && ($existing = Broadcast::withTrashed()->where($submission)->first())) {
                    return $existing;
                }

                $sourceAudience = $this->validatedAudience($data['audience'] ?? ['type' => 'all']);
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
                    $submission,
                ): array {
                    $broadcast = $submission
                        ? Broadcast::withTrashed()->createOrFirst($submission, $attributes)
                        : Broadcast::create($attributes);
                    if (! $broadcast->wasRecentlyCreated) {
                        return [$broadcast, false];
                    }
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

                    return $this->prepare($broadcast->setRelation('template', $template), revalidate: false);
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

    public function preview(array $audience, int $limit = 5, int $page = 1): array
    {
        try {
            $audience = $this->validatedAudience($audience);
            $import = ($audience['type'] ?? null) === 'csv'
                ? $this->parsePhoneImport($audience)
                : null;
            $resolved = $import === null
                ? DB::transaction(fn () => $this->resolveAudience($audience, null, $limit, $page))
                : $this->resolveAudience($audience, $import, $limit, $page);

            return [
                ...$resolved,
                'import_summary' => $import['summary'] ?? null,
                'page' => $page,
                'per_page' => $limit,
                'last_page' => max(1, (int) ceil($resolved['count'] / $limit)),
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function writeRejectedRows(array $audience, callable $write): void
    {
        try {
            $write(['source', 'row', 'phone_number', 'reason']);
            $this->parsePhoneImport($audience, fn (array $row) => $write(array_values($row)));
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
                ->with('owner.assignedRole')
                ->where('status', 'scheduled')
                ->whereNotNull('scheduled_at')
                ->where('scheduled_at', '<=', now())
                ->eachById(function (Broadcast $broadcast) use (&$count) {
                    try {
                        $owner = $broadcast->owner;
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

    public function retry(Broadcast $broadcast, string $status = 'failed', ?int $recipientId = null): int
    {
        try {
            if ($broadcast->trashed() || in_array($broadcast->status, ['draft', 'scheduled', 'cancelled', 'paused'], true)) {
                return 0;
            }
            $this->assertReady($broadcast->template);
            $queued = DB::transaction(function () use ($broadcast, $status, $recipientId): int {
                $current = Broadcast::query()->whereKey($broadcast->id)->lockForUpdate()->firstOrFail();
                if (in_array($current->status, ['draft', 'scheduled', 'cancelled', 'paused'], true)) {
                    return 0;
                }

                $recipientQuery = $current->recipients()->where('status', $status)
                    ->when($recipientId !== null, fn ($query) => $query->whereKey($recipientId));
                if ($status === 'pending') {
                    $recipientQuery->whereNull('message_id');
                }
                if ($status === 'failed') {
                    $recipientQuery->where(function ($query): void {
                        $query->whereNull('message_id')
                            ->orWhereHas('message', fn ($messageQuery) => $messageQuery->where('status', 'failed')->whereNull('message_id'));
                    });
                }
                $count = (clone $recipientQuery)->count();
                if ($count === 0) {
                    return 0;
                }
                if ($status === 'failed') {
                    EnquiryApiLog::whereIn('broadcast_recipient_id', (clone $recipientQuery)->select('broadcast_recipients.id'))
                        ->whereNull('whatsapp_message_id')->update([
                            'status' => 'queued', 'status_at' => now(), 'message_id' => null,
                            'error_code' => null, 'error_reason' => null,
                        ]);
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

    public function cancel(Broadcast $broadcast, bool $delete = false): bool
    {
        try {
            return DB::transaction(function () use ($broadcast, $delete): bool {
                $current = Broadcast::query()
                    ->where('owner_id', $broadcast->owner_id)
                    ->whereKey($broadcast->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $active = in_array($current->status, ['draft', 'scheduled', 'queued', 'sending', 'paused', 'stalled'], true);
                if (! $active && ! $delete) {
                    return false;
                }

                if ($active) {
                    $current->recipients()->whereIn('status', ['pending', 'queued'])->update([
                        'status' => 'skipped',
                        'error' => 'Cancelled before processing.',
                        'updated_at' => now(),
                    ]);
                    $current->update(['status' => 'cancelled', 'completed_at' => now()]);
                    $this->refreshCounters($current);
                }
                EnquiryApiLog::whereIn('broadcast_recipient_id', $current->recipients()
                    ->where('status', 'skipped')->select('id'))->whereNull('whatsapp_message_id')
                    ->update(['status' => 'cancelled', 'status_at' => now()]);
                MessageQueueJobs::changed((int) $current->owner_id);
                MessageQueueJobs::removeBroadcast((int) $current->owner_id, (int) $current->id);
                if ($delete) {
                    $current->delete();
                }

                return true;
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function settleQueue(Broadcast $broadcast): void
    {
        $this->refreshCounters($broadcast);
        $this->completeIfFinished((int) $broadcast->id, (int) $broadcast->owner_id);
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
                $broadcast = Broadcast::withTrashed()->where('owner_id', $recipient->owner_id)
                    ->lockForUpdate()->find($recipient->broadcast_id);
                if ($newStatus === 'queued' && (! $broadcast || $broadcast->trashed() || $broadcast->status === 'cancelled')) {
                    $newStatus = 'skipped';
                    $attributes['error'] = 'Cancelled before processing.';
                }
                $current = BroadcastRecipient::query()
                    ->where('owner_id', $recipient->owner_id)
                    ->where('broadcast_id', $recipient->broadcast_id)
                    ->whereKey($recipient->id)
                    ->lockForUpdate()
                    ->first();
                if (! $current || ($recipient->status === 'processing'
                    && ($current->status !== 'processing' || (int) $current->attempt_count !== (int) $recipient->attempt_count))) {
                    return null;
                }

                $oldCounts = self::statusCounters((string) $current->status);
                $newCounts = self::statusCounters($newStatus);
                $current->update(array_merge($attributes, ['status' => $newStatus]));
                if (in_array($newStatus, ['queued', 'skipped'], true)) {
                    EnquiryApiLog::where('broadcast_recipient_id', $current->id)->whereNull('whatsapp_message_id')
                        ->update([
                            'status' => $newStatus === 'skipped' ? 'cancelled' : 'queued',
                            'status_at' => now(), 'error_code' => null, 'error_reason' => null,
                        ]);
                }

                $changes = [];
                foreach ($newCounts as $column => $value) {
                    $delta = $value - $oldCounts[$column];
                    if ($delta !== 0) {
                        $changes[$column] = $delta;
                    }
                }
                if ($changes !== []) {
                    $broadcastQuery = Broadcast::withTrashed()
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

                MessageQueueJobs::changed((int) $recipient->owner_id, 'broadcast', (int) $current->id, $newStatus);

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
                MessageQueueJobs::changed((int) $recipient->owner_id, 'broadcast', (int) $current->id, 'processing');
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
            $body = $personalization['body'] ?? [];
            foreach (TemplateSendBuilder::placeholders($template->body_text) as $name) {
                $config = $body[$name] ?? $personalization[$name] ?? null;
                $values[$name] = $this->resolveVariable($contact, $config);
            }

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

    private function prepare(Broadcast $broadcast, bool $scheduledDue = false, bool $optInConfirmed = false, bool $revalidate = true): array
    {
        try {
            return DB::transaction(function () use ($broadcast, $scheduledDue, $optInConfirmed, $revalidate): array {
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
                if ($revalidate) {
                    $eligible = $this->audienceContactQuery($audience)->select('contacts.id');
                    $current->recipients()->where('status', 'pending')->whereNotIn('contact_id', $eligible)
                        ->update(['status' => 'skipped', 'error' => 'Contact no longer matches the broadcast audience.', 'updated_at' => now()]);
                }
                $this->assertAudienceMatched($current);

                if (! $scheduledDue && $current->scheduled_at && $current->scheduled_at->isFuture()) {
                    $current->update(['status' => 'scheduled', 'audience' => $audience]);
                    MessageQueueJobs::changed((int) $current->owner_id);
                    if ($revalidate) {
                        $this->refreshCounters($current);
                    }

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
            DB::transaction(function () use ($broadcast): void {
                $current = Broadcast::forOwner((int) $broadcast->owner_id)->lockForUpdate()->find($broadcast->id);
                if ($current && in_array($current->status, ['queued', 'sending'], true)) {
                    Queue::push(new DispatchBroadcastRecipients((int) $broadcast->id, (int) $broadcast->owner_id));
                    MessageQueueJobs::changed((int) $broadcast->owner_id);
                }
            });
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
                $hasMore = DB::transaction(function () use ($broadcast, $config, &$lastId): bool {
                    $fresh = Broadcast::forOwner((int) $broadcast->owner_id)->lockForUpdate()->find($broadcast->id);
                    if (! $fresh || ! in_array($fresh->status, ['queued', 'sending'], true)) {
                        return false;
                    }

                    $recipients = $broadcast->recipients()
                        ->whereIn('status', ['queued', 'pending'])
                        ->whereNull('message_id')
                        ->where('id', '>', $lastId)
                        ->orderBy('id')
                        ->limit($this->recipientBatchSize())
                        ->get(['id', 'owner_id', 'broadcast_id']);
                    if ($recipients->isEmpty()) {
                        return false;
                    }

                    $lastId = (int) $recipients->last()->id;
                    $broadcast->recipients()->whereIn('id', $recipients->modelKeys())->update(['queue_connection_id' => $config?->id]);
                    $jobs = $recipients->map(fn (BroadcastRecipient $recipient) => new SendBroadcastRecipient(
                        $recipient->id,
                        (int) $broadcast->owner_id,
                        $config?->id,
                        $config?->phone_number_id,
                        (int) $broadcast->id,
                    ))->all();
                    Queue::bulk($jobs);
                    return true;
                });
            } while ($hasMore);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function resolveAudience(array $audience, ?array $import, int $limit, int $page): array
    {
        try {
            $offset = ($page - 1) * $limit;
            if (($audience['type'] ?? 'all') !== 'csv') {
                $afterExclusions = $this->audienceContactQuery($audience, requirePhone: false)
                    ->selectRaw('COUNT(*) as retained, COUNT(DISTINCT CASE WHEN '.$this->hasPhoneNumber()
                        .' THEN '.$this->contactPhoneNumber().' END) as eligible')
                    ->first();
                $count = (int) $afterExclusions->eligible;
                $retained = (int) $afterExclusions->retained;
                $hasIncludes = (bool) $audience['tag_ids'];
                $hasExcludes = (bool) $audience['exclude_tag_ids'];
                $totalContacts = $hasIncludes || $hasExcludes ? Contact::query()->count() : $retained;
                $matched = match (true) {
                    ! $hasExcludes => $retained,
                    ! $hasIncludes => $totalContacts,
                    default => $this->audienceContactQuery($audience, applyExclusions: false, requirePhone: false)->count(),
                };
                $sample = $count > $offset
                    ? $this->audienceContactQuery($audience)->orderBy('contacts.id')->forPage($page, $limit)
                        ->get(self::CONTACT_COLUMNS)->map(fn (Contact $contact) => $this->previewContact($contact))->all()
                    : [];

                return [
                    'count' => $count,
                    'total_contacts' => $totalContacts,
                    'matched_contacts' => $matched,
                    'existing_contacts' => $count,
                    'new_contacts' => 0,
                    'excluded_contacts' => $matched - $retained,
                    'ineligible_contacts' => $retained - $count,
                    'sample' => $sample,
                ];
            }

            $phones = $import['phones'] ?? $this->parsePhones($audience);
            $excludeTagIds = $audience['exclude_tag_ids'] ?? [];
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
                    if ($count >= $offset && count($sample) < $limit) {
                        $sample[] = $this->previewContact($contact, '+'.$phone);
                    }
                    $count++;
                }
            }

            return [
                'count' => $count,
                'total_contacts' => count($phones),
                'matched_contacts' => count($phones),
                'existing_contacts' => $existingCount,
                'new_contacts' => $newCount,
                'excluded_contacts' => $excludedCount,
                'ineligible_contacts' => 0,
                'sample' => $sample,
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function previewContact(?Contact $contact, ?string $fallbackPhone = null): array
    {
        return [
            'id' => $contact?->id,
            'name' => $contact?->name,
            'phone' => $contact?->phone ?: ($contact?->phone_normalized ?: $fallbackPhone),
            'email' => $contact?->email,
            'company' => $contact?->company,
        ];
    }

    private function validatedAudience(array $audience): array
    {
        $include = array_values(array_unique(array_map('intval', $audience['tag_ids'] ?? [])));
        $exclude = array_values(array_unique(array_map('intval', $audience['exclude_tag_ids'] ?? [])));
        $ids = array_values(array_unique([...$include, ...$exclude]));
        if ($ids && Tag::query()->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['audience' => 'Select tags that belong to this workspace.']);
        }

        $audience['tag_ids'] = ($audience['type'] ?? 'all') === 'csv' ? [] : $include;
        $audience['exclude_tag_ids'] = $exclude;

        return $audience;
    }

    private function contactsWithTags(array $ids, string $table = 'contacts'): QueryBuilder
    {
        return DB::table('contact_tag')
            ->selectRaw('1')
            ->join('tags', 'tags.id', '=', 'contact_tag.tag_id')
            ->whereColumn('contact_tag.contact_id', "$table.id")
            ->whereColumn('tags.owner_id', "$table.owner_id")
            ->whereIn('contact_tag.tag_id', $ids);
    }

    private function legacyPhoneNumber(string $table = 'contacts'): string
    {
        $phone = "TRIM($table.phone)";
        foreach (['+', ' ', '-', '(', ')', '.'] as $character) {
            $phone = "REPLACE($phone, '$character', '')";
        }

        return "(CASE WHEN LENGTH($phone) BETWEEN 10 AND 17 AND SUBSTR($phone, 1, 2) = '00' THEN SUBSTR($phone, 3) ELSE $phone END)";
    }

    private function contactPhoneNumber(): string
    {
        return 'COALESCE(NULLIF(contacts.phone_normalized, \'\'), '.$this->legacyPhoneNumber().')';
    }

    private function hasPhoneNumber(): string
    {
        // Contact writes store normalized digits. Check legacy addresses with the same format limits.
        $phone = $this->contactPhoneNumber();
        $digitsRemoved = $phone;
        foreach (range(0, 9) as $digit) {
            $digitsRemoved = "REPLACE($digitsRemoved, '$digit', '')";
        }

        return "($digitsRemoved = '' AND LENGTH($phone) BETWEEN 7 AND 15 AND SUBSTR($phone, 1, 1) BETWEEN '1' AND '9')";
    }

    private function audienceContactQuery(array $audience, bool $applyExclusions = true, bool $requirePhone = true): Builder
    {
        $query = Contact::query();
        $this->applyAudienceTags($query, $audience, 'contacts', $applyExclusions);
        if ($requirePhone) {
            $query->whereRaw($this->hasPhoneNumber());
            if (($audience['type'] ?? 'all') !== 'csv') {
                $this->deduplicateLegacyContacts($query, $audience);
            }
        }

        return $query;
    }

    private function applyAudienceTags(Builder|QueryBuilder $query, array $audience, string $table, bool $applyExclusions = true): void
    {
        $include = $audience['tag_ids'] ?? [];
        if (($audience['type'] ?? 'all') !== 'csv' && $include) {
            $query->whereExists($this->contactsWithTags($include, $table));
        }
        if ($applyExclusions && ($exclude = $audience['exclude_tag_ids'] ?? [])) {
            $query->whereNotExists($this->contactsWithTags($exclude, $table));
        }
    }

    private function deduplicateLegacyContacts(Builder $query, array $audience): void
    {
        // Canonical numbers are unique per workspace. A legacy row can share the same destination.
        $phone = $this->legacyPhoneNumber();
        $preferred = DB::table('contacts as peer')->whereColumn('peer.owner_id', 'contacts.owner_id')
            ->where(function (QueryBuilder $matches) use ($phone): void {
                $matches->whereRaw("peer.phone_normalized = $phone")
                    ->orWhere(function (QueryBuilder $older) use ($phone): void {
                        $older->whereRaw("NULLIF(peer.phone_normalized, '') IS NULL")
                            ->whereColumn('peer.id', '<', 'contacts.id')
                            ->whereRaw($this->legacyPhoneNumber('peer')." = $phone");
                    });
            });
        $this->applyAudienceTags($preferred, $audience, 'peer');
        $query->where(fn (Builder $contacts) => $contacts->whereRaw("NULLIF(contacts.phone_normalized, '') IS NOT NULL")
            ->orWhereNotExists($preferred));
    }

    public function recipientStillEligible(Broadcast $broadcast, int $contactId): bool
    {
        $audience = $broadcast->audience ?: [];
        $this->assertPhoneAudienceOptIn($audience);

        return $this->audienceContactQuery($audience)->whereKey($contactId)->exists();
    }

    private function lookupPhoneContacts(int $ownerId, array $phones, array $excludeTagIds = []): array
    {
        try {
            if (! $phones) {
                return ['all' => [], 'eligible' => []];
            }

            $query = Contact::query()->select(self::CONTACT_COLUMNS)
                ->where('contacts.owner_id', $ownerId)
                ->where(function (Builder $matches) use ($phones): void {
                    $matches->whereIn('contacts.phone_normalized', $phones)
                        ->orWhere(function (Builder $legacy) use ($phones): void {
                            $legacy->where(fn (Builder $missing) => $missing->whereNull('contacts.phone_normalized')
                                ->orWhere('contacts.phone_normalized', ''))
                                ->whereIn(DB::raw($this->legacyPhoneNumber()), $phones);
                        });
                });
            if ($excludeTagIds) {
                $query->addSelect(['audience_excluded' => $this->contactsWithTags($excludeTagIds)->limit(1)]);
            }

            $all = $eligible = $excluded = [];
            foreach ($query->orderBy('contacts.id')->get() as $contact) {
                $phone = Phone::normalize($contact->phone_normalized ?: $contact->phone);
                if (! $phone) {
                    continue;
                }
                $all[$phone] ??= $contact;
                if ($excludeTagIds && $contact->audience_excluded) {
                    $excluded[$phone] = true;
                } else {
                    $eligible[$phone] ??= $contact;
                }
            }

            return ['all' => $all, 'eligible' => array_diff_key($eligible, $excluded)];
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
                $excludeTagIds = $sourceAudience['exclude_tag_ids'] ?? [];
                foreach (array_chunk($phones, $this->recipientBatchSize()) as $phoneBatch) {
                    $found = $this->lookupPhoneContacts((int) $broadcast->owner_id, $phoneBatch, $excludeTagIds);
                    $missing = array_diff_key(array_combine($phoneBatch, $phoneBatch), $found['all']);
                    $timestamp = now();
                    $rows = array_map(fn ($phone) => [
                        'owner_id' => $broadcast->owner_id,
                        'phone' => '+'.$phone,
                        'phone_normalized' => $phone,
                        'name' => Contact::providedName($recipientNames[$phone] ?? null, $phone),
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ], array_values($missing));
                    $eligible = $found['eligible'];
                    if ($rows) {
                        DB::table('contacts')->insertOrIgnore($rows);
                        $eligible += $this->lookupPhoneContacts((int) $broadcast->owner_id, array_values($missing), $excludeTagIds)['eligible'];
                    }

                    $this->insertRecipientRows(
                        $broadcast,
                        collect($eligible)->unique('id')->values(),
                        $template,
                        $personalization,
                        $recipientValues,
                        $apiKey,
                        $newRecipientStatus,
                    );
                }
            } else {
                $this->audienceContactQuery($sourceAudience)->select(self::CONTACT_COLUMNS)->chunkById(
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
                    'id',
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
                    ? $recipientValues[(string) $phone]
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
            if (! $broadcast->recipients()->where('status', 'pending')->exists()) {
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

            if ($type !== 'csv' && ! empty($audience['tag_ids'])) {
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
